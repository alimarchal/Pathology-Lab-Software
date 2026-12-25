<?php

namespace App\Support\Database\MariaDb;

use Illuminate\Database\Connection;
use RuntimeException;

/**
 * Writes the MariaDB schema from a migrated PostgreSQL database, so the two never drift apart: the migrations stay PostgreSQL and
 * `php artisan db:mariadb-schema` renews database/schema/mariadb-schema.sql after each new one.
 *
 * What PostgreSQL has and MariaDB lacks:
 *  - partial and expression unique indexes  -> unique keys over invisible generated columns that are NULL for rows outside the index
 *  - partial plain indexes, INCLUDE         -> full indexes; trigram indexes are left out (searches scan)
 *  - partitions of the append-only tables   -> one table (MariaDB allows no foreign keys on a partitioned table)
 *  - plpgsql triggers, exclusion constraint -> hand-written in database/schema/mariadb-triggers.sql
 */
final class SchemaExporter
{
    public const SEPARATOR = '-- @@';

    /** Reference rows the migrations insert; a new table with such rows must be added here (the export refuses to miss one). */
    private const DATA = ['migrations', 'permissions', 'accounting_account_types', 'accounting_voucher_types', 'analyzer_machine_models'];

    /** @var array<string, array<string, object>> table => column => definition */
    private array $columns = [];

    public function __construct(private readonly Connection $pg) {}

    /** @return list<string> */
    public function statements(): array
    {
        $tables = $this->pg->select("SELECT c.oid, c.relname AS name FROM pg_class c WHERE c.relkind IN ('r','p') AND c.relnamespace = 'public'::regnamespace AND NOT c.relispartition ORDER BY c.relname");
        foreach ($tables as $t) {
            foreach ($this->pg->select("SELECT a.attname AS name, format_type(a.atttypid, a.atttypmod) AS type, a.attnotnull AS required, a.attgenerated <> '' AS generated, pg_get_expr(d.adbin, d.adrelid) AS expr
                FROM pg_attribute a LEFT JOIN pg_attrdef d ON d.adrelid = a.attrelid AND d.adnum = a.attnum WHERE a.attrelid = ? AND a.attnum > 0 AND NOT a.attisdropped ORDER BY a.attnum", [$t->oid]) as $c) {
                $this->columns[$t->name][$c->name] = $c;
            }
        }
        $out = array_map(fn ($t) => $this->table($t->name, (int) $t->oid), $tables);

        foreach ($tables as $t) {
            $rows = $this->pg->table($t->name)->orderBy(array_key_first($this->columns[$t->name]))->get();
            if ($rows->isEmpty()) {
                continue;
            }
            if (! in_array($t->name, self::DATA, true)) {
                throw new RuntimeException("Table {$t->name} has rows: export from a database that is migrated but not seeded.");
            }
            foreach ($rows->chunk(100) as $chunk) {
                $columns = array_keys((array) $chunk->first());
                $out[] = 'INSERT INTO '.$this->q($t->name).' ('.implode(', ', array_map($this->q(...), $columns)).') VALUES'."\n"
                    .$chunk->map(fn ($r) => '('.implode(', ', array_map($this->value(...), (array) $r)).')')->implode(",\n");
            }
        }

        return $out;
    }

    /** @return array<string, list<string>> after statements(): table => columns that may be NULL, for the order of lists */
    public function nullable(): array
    {
        return array_filter(array_map(fn (array $columns) => array_values(array_map(fn ($c) => $c->name, array_filter($columns, fn ($c) => ! $c->required && ! $c->generated))), $this->columns));
    }

    private function table(string $table, int $oid): string
    {
        $lines = [];
        foreach ($this->columns[$table] as $c) {
            $lines[] = $this->column($c);
        }
        $virtual = $keys = [];
        $indexes = $this->pg->select("SELECT i.relname AS name, x.indisunique AS uniq, x.indisprimary AS primary, x.indnkeyatts AS n, am.amname AS method, pg_get_expr(x.indpred, x.indrelid) AS pred,
                (SELECT json_agg(json_build_object('def', pg_get_indexdef(x.indexrelid, k, true), 'col', (SELECT attname FROM pg_attribute WHERE attrelid = x.indrelid AND attnum = x.indkey[k - 1] AND x.indkey[k - 1] > 0), 'desc', x.indoption[k - 1] & 1 = 1) ORDER BY k)
                 FROM generate_series(1, x.indnatts) k) AS cols
            FROM pg_index x JOIN pg_class i ON i.oid = x.indexrelid JOIN pg_am am ON am.oid = i.relam WHERE x.indrelid = ? ORDER BY x.indisprimary DESC, i.relname", [$oid]);
        $seen = [];
        foreach ($indexes as $i) {
            if (! in_array($i->method, ['btree'], true)) {
                continue;
            }
            $parts = [];
            foreach (json_decode($i->cols) as $n => $c) {
                if ($i->uniq && $n >= $i->n) {
                    continue; // INCLUDE columns of a unique index would weaken it
                }
                if ($c->col !== null) {
                    $parts[] = $this->q($c->col).($this->isText($table, $c->col) ? '(191)' : '').($c->desc ?? false ? ' DESC' : '');
                } elseif ($i->uniq) {
                    $parts[] = $this->q($this->virtual($virtual, $c->def, $this->expressionType($table, $c->def)));
                } elseif (str_starts_with($c->def, 'lower(')) {
                    $parts[] = $this->q($this->virtual($virtual, $c->def, $this->expressionType($table, $c->def)));
                }
            }
            if ($i->uniq && $i->pred !== null && ! $this->impliedByNulls($i->pred, $parts)) {
                $parts[] = $this->q($this->virtual($virtual, "CASE WHEN {$i->pred} THEN 1 END", 'tinyint'));
            }
            $key = implode(', ', $parts);
            if ($parts === [] || (! $i->uniq && isset($seen[$key]))) {
                continue;
            }
            $seen[$key] = true;
            $keys[] = $i->primary ? "PRIMARY KEY ({$key})" : ($i->uniq ? 'UNIQUE KEY ' : 'KEY ').$this->q($i->name)." ({$key})";
        }

        foreach ($this->pg->select("SELECT conname AS name, contype AS type, pg_get_constraintdef(oid) AS def, confdeltype AS del FROM pg_constraint WHERE conrelid = ? AND contype IN ('c','f') AND conparentid = 0 ORDER BY contype, conname", [$oid]) as $c) {
            if (str_contains($c->def, 'CURRENT_DATE')) {
                continue; // MariaDB allows no clock in a CHECK: see mariadb-triggers.sql
            }
            // SET NULL on part of a key and deferred checking do not exist: triggers and the order of writing cover them
            $keys[] = 'CONSTRAINT '.$this->q($c->name).' '.($c->type === 'c'
                ? 'CHECK ('.Expression::translate(substr($c->def, 6)).')'
                : preg_replace(['/"/', '/ ON DELETE SET NULL \\([a-z_, ]+\\)/', '/ DEFERRABLE.*$/'], ['`', '', ''], $c->def));
        }

        return 'CREATE TABLE '.$this->q($table)." (\n    ".implode(",\n    ", [...$lines, ...$virtual, ...$keys])."\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_nopad_bin";
    }

    private function column(object $c): string
    {
        $type = $this->type($c->type);
        $sql = $this->q($c->name).' '.$type;
        if ($c->generated) {
            return "{$sql} GENERATED ALWAYS AS (".Expression::translate($c->expr).') STORED';
        }
        if ($c->expr !== null && str_starts_with($c->expr, 'nextval(')) {
            return "{$sql} NOT NULL AUTO_INCREMENT";
        }
        $sql .= $c->required ? ' NOT NULL' : ' NULL';

        $check = match (true) { // what the PostgreSQL type refuses by itself
            $c->type === 'jsonb' => " CHECK (json_valid({$this->q($c->name)}))",
            $c->type === 'boolean' => " CHECK ({$this->q($c->name)} IN (0, 1))",
            $c->type === 'inet' => " CHECK ({$this->q($c->name)} IS NULL OR is_ipv4({$this->q($c->name)}) OR is_ipv6({$this->q($c->name)}))",
            str_starts_with($c->type, 'time ') || str_starts_with($c->type, 'time(') => " CHECK ({$this->q($c->name)} BETWEEN '00:00:00' AND '23:59:59')",
            default => '',
        };

        return $c->expr === null ? $sql.$check : $sql.' DEFAULT '.match (true) {
            in_array($c->expr, ['now()', 'CURRENT_TIMESTAMP'], true) => 'current_timestamp(6)',
            $c->expr === 'CURRENT_DATE' => '(current_date)',
            default => Expression::translate($c->expr),
        }.$check;
    }

    private function type(string $pg): string
    {
        return match (true) {
            $pg === 'uuid' => 'uuid',
            $pg === 'boolean' => 'tinyint(1)',
            $pg === 'integer' => 'int',
            $pg === 'smallint', $pg === 'bigint', $pg === 'date' => $pg,
            $pg === 'text' => 'longtext',
            $pg === 'jsonb', $pg === 'json' => 'longtext',
            $pg === 'inet' => 'varchar(45)',
            (bool) preg_match('/^character varying\((\d+)\)$/', $pg, $m) => "varchar({$m[1]})",
            (bool) preg_match('/^character\((\d+)\)$/', $pg, $m) => "char({$m[1]})",
            (bool) preg_match('/^numeric\((\d+),(\d+)\)$/', $pg, $m) => "decimal({$m[1]},{$m[2]})",
            (bool) preg_match('/^timestamp(\(\d\))? with/', $pg) => 'datetime(6)',
            (bool) preg_match('/^time(\(\d\))? without/', $pg) => 'time',
            default => throw new RuntimeException("No MariaDB type for {$pg}."),
        };
    }

    private function isText(string $table, string $column): bool
    {
        return in_array($this->columns[$table][$column]->type, ['text', 'jsonb'], true);
    }

    /** @param  array<string, string>  $virtual */
    private function virtual(array &$virtual, string $expression, string $type): string
    {
        $sql = Expression::translate($expression);
        $name = 'k_'.match (true) { // k_branch_id and k_lower_mrn are used by name: Engine::optionalId() and Engine::lower()
            preg_match('/^COALESCE\((\w+),/', $sql, $m) === 1 => $m[1],
            preg_match('/^lower\(\(?`?(\w+)`?\)?\)$/', $sql, $m) === 1 => 'lower_'.$m[1],
            default => substr(md5($sql), 0, 10),
        };
        $virtual[$name] = $this->q($name)." {$type} GENERATED ALWAYS AS ({$sql}) VIRTUAL INVISIBLE";

        return $name;
    }

    private function expressionType(string $table, string $expression): string
    {
        preg_match('/([a-z_]+)(\)|::|,)/', preg_replace('/^(lower|coalesce)\(/i', '', ltrim($expression, '(')), $m) || throw new RuntimeException("Cannot type {$expression}.");

        return $this->type($this->columns[$table][$m[1]]->type);
    }

    /** `WHERE x IS NOT NULL` needs nothing when x is in the key: a NULL never collides in either engine. */
    private function impliedByNulls(string $predicate, array $parts): bool
    {
        return preg_match('/^\(([a-z_]+) IS NOT NULL\)$/', $predicate, $m) === 1 && in_array($this->q($m[1]), $parts, true);
    }

    private function value(mixed $v): string
    {
        return match (true) {
            $v === null => 'NULL',
            is_bool($v) => $v ? '1' : '0',
            is_int($v) => (string) $v,
            default => "'".str_replace(['\\', "'"], ['\\\\', "''"], preg_replace('/^(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d(\.\d+)?)\+00$/', '$1', (string) $v))."'",
        };
    }

    private function q(string $name): string
    {
        return "`{$name}`";
    }
}
