<?php

namespace App\Support\Database\MariaDb;

use Closure;
use Illuminate\Database\MariaDbConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Processors\MariaDbProcessor;
use Illuminate\Database\Query\Processors\PostgresProcessor;
use Illuminate\Filesystem\Filesystem;
use RuntimeException;

/** MariaDB for an application written on PostgreSQL: statements are translated on the way in, rows are typed on the way out. */
final class Connection extends MariaDbConnection
{
    private ?SqlTranslator $translator = null;

    private bool $holdsLocks = false;

    protected function run($query, $bindings, Closure $callback)
    {
        [$query, $bindings] = $this->translator()->translate($query, $bindings);
        $locking = str_contains($query, 'AS lab_lock');

        $result = parent::run($query, $bindings, $callback);
        if ($locking && ! $this->pretending()) {
            $this->holdsLocks = true;
            if ((int) ((array) $result[0])['lab_lock'] !== 1) {
                throw new RuntimeException('Another user is saving the same thing. Try again.');
            }
        }

        return $result;
    }

    public function prepareBindings(array $bindings)
    {
        foreach (parent::prepareBindings($bindings) as $key => $value) {
            // an ISO moment with an offset: PostgreSQL reads it, MariaDB wants plain UTC
            if (is_string($value) && preg_match('/^\d{4}-\d\d-\d\d[T ]\d\d:\d\d(:\d\d(\.\d+)?)?(Z|[+-]\d\d(:?\d\d)?)$/', $value)) {
                $value = (new \DateTimeImmutable($value))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
            }
            $bindings[$key] = $value;
        }

        return $bindings;
    }

    /** Laravel's transaction() commits on the PDO itself, not through commit(). */
    public function transaction(Closure $callback, $attempts = 1)
    {
        try {
            return parent::transaction($callback, $attempts);
        } finally {
            $this->releaseLocks();
        }
    }

    /** Written as in PostgreSQL ('' for a quote, a plain backslash): the translator adds MariaDB's own escaping to every literal. */
    protected function escapeString($value)
    {
        return "'".str_replace("'", "''", $value)."'";
    }

    public function commit()
    {
        parent::commit();
        $this->releaseLocks();
    }

    public function rollBack($toLevel = null)
    {
        parent::rollBack($toLevel);
        $this->releaseLocks();
    }

    protected function getDefaultQueryGrammar()
    {
        return new QueryGrammar($this);
    }

    protected function getDefaultPostProcessor()
    {
        return new class extends MariaDbProcessor
        {
            public function processInsertGetId(Builder $query, $sql, $values, $sequence = null)
            {
                return (new PostgresProcessor)->processInsertGetId($query, $sql, $values, $sequence);
            }
        };
    }

    public function getSchemaState(?Filesystem $files = null, ?callable $processFactory = null)
    {
        return new SchemaState($this, $files, $processFactory);
    }

    private function releaseLocks(): void
    {
        if ($this->holdsLocks && $this->transactionLevel() === 0) {
            $this->holdsLocks = false;
            $this->getPdo()->query('SELECT RELEASE_ALL_LOCKS()')->closeCursor();
        }
    }

    private function translator(): SqlTranslator
    {
        return $this->translator ??= new SqlTranslator((bool) $this->getPdo()->query("SELECT CONVERT_TZ('2026-01-01', 'UTC', 'Asia/Karachi') IS NOT NULL")->fetchColumn());
    }
}
