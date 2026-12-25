<?php

namespace App\Support\Database\MariaDb;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\MariaDbGrammar;
use Illuminate\Database\Query\JoinLateralClause;

final class QueryGrammar extends MariaDbGrammar
{
    /** @var array<string, list<string>>|null table => columns that may be NULL (written by db:mariadb-schema) */
    private static ?array $nullable = null;

    /**
     * Two habits of PostgreSQL that people see in every list: NULL comes after everything else (first when descending), and names stand in
     * dictionary order, while columns here compare byte for byte ("Zahid" before "ali").
     */
    protected function compileOrdersToArray(Builder $query, $orders)
    {
        $compiled = parent::compileOrdersToArray($query, $orders);
        foreach ($orders as $i => $order) {
            if (! is_string($order['column'] ?? null) || ! isset($order['direction'])) {
                continue; // raw SQL says for itself what it wants
            }
            $column = $this->wrap($order['column']);
            $text = preg_match('/(^|[._])name$/', $order['column']) && ($query->joins === null || str_contains($order['column'], '.'));
            $compiled[$i] = ($this->mayBeNull($query, $order['column']) ? "{$column} IS NULL {$order['direction']}, " : '')
                .$column.($text ? ' COLLATE utf8mb4_unicode_ci ' : ' ').$order['direction'];
        }

        return $compiled;
    }

    private function mayBeNull(Builder $query, string $column): bool
    {
        self::$nullable ??= is_file($file = database_path('schema/mariadb-nullable.php')) ? require $file : [];
        $tables = [];
        foreach ([$query->from, ...array_map(fn ($join) => $join->table, $query->joins ?? [])] as $table) {
            if (is_string($table)) {
                [$name, $alias] = array_pad(preg_split('/\\s+as\\s+/i', $table), 2, null);
                $tables[$alias ?? $name] = $name;
            }
        }
        [$owner, $name] = str_contains($column, '.') ? explode('.', $column, 2) : [array_key_first($tables), $column];

        return in_array($name, self::$nullable[$tables[$owner] ?? ''] ?? [], true);
    }

    /** `whereDate` compares days: PostgreSQL cuts a full moment down to its day, MariaDB would compare it with midnight. */
    protected function whereDate(Builder $query, $where)
    {
        return 'date('.$this->wrap($where['column']).') '.$where['operator'].' cast('.$this->parameter($where['value']).' as date)';
    }

    /** Written the PostgreSQL way; the translator turns it into scalar subqueries. */
    public function compileJoinLateral(JoinLateralClause $join, string $expression): string
    {
        return trim("{$join->type} join lateral {$expression} on true");
    }

    /** `->distinct('column')` means DISTINCT ON in this application; Laravel's MySQL grammar would quietly drop the column. */
    protected function compileColumns(Builder $query, $columns)
    {
        if ($query->aggregate === null && is_array($query->distinct)) {
            return 'select distinct on ('.$this->columnize($query->distinct).') '.$this->columnize($columns);
        }

        return parent::compileColumns($query, $columns);
    }

    /**
     * Skips rows that exist and still reports every other error, which INSERT IGNORE hides. It also locks the existing row for writing at once:
     * INSERT IGNORE takes a shared lock, and two requests that then ask for FOR UPDATE would deadlock.
     */
    public function compileInsertOrIgnore(Builder $query, array $values)
    {
        $row = is_array(reset($values)) ? reset($values) : $values;
        $column = $this->wrap(array_key_exists('id', $row) ? 'id' : (string) array_key_first($row));

        return $this->compileInsert($query, $values).' on duplicate key update '.$column.' = '.$this->wrapTable($query->from).'.'.$column;
    }

    /** Keys are UUIDs, so there is no last insert id: MariaDB returns the key of the new row, as PostgreSQL does. */
    public function compileInsertGetId(Builder $query, $values, $sequence)
    {
        return $this->compileInsert($query, $values).' returning '.$this->wrap($sequence ?: 'id');
    }
}
