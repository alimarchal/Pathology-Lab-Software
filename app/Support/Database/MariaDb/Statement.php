<?php

namespace App\Support\Database\MariaDb;

use PDO;
use PDOStatement;

/** Hands rows over in the shape PostgreSQL gives them: real booleans, whole numbers as int, moments with their +00 offset. */
final class Statement extends PDOStatement
{
    /** @var array<int, array{0: string, 1: string}>|null */
    private ?array $casts = null;

    /** @var array<string, int> the last position of each column name */
    private array $last = [];

    protected function __construct() {}

    public function execute(?array $params = null): bool
    {
        $this->casts = null;

        return parent::execute($params);
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        $rows = parent::fetchAll($mode, ...$args);
        if ($rows !== [] && ! $args && $this->casts() !== []) {
            foreach ($rows as $i => $row) {
                $rows[$i] = $this->convert($row);
            }
        }

        return $rows;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        $row = parent::fetch($mode, $cursorOrientation, $cursorOffset);

        return $row === false ? false : $this->convert($row);
    }

    private function convert(mixed $row): mixed
    {
        foreach ($this->casts() as $n => [$name, $kind]) {
            if (! is_int($name) && ($this->last[$name] ?? $n) !== $n) {
                continue; // the same name again further on: that column is the one in the row
            }
            if (is_object($row)) {
                $value = $row->{$name} ?? null;
            } elseif (is_array($row)) {
                $name = array_key_exists($name, $row) ? $name : $n;
                $value = $row[$name] ?? null;
            } else {
                return $row;
            }
            if ($value === null) {
                continue;
            }
            $value = match ($kind) {
                'bool' => (bool) $value,
                'flag' => in_array($value, [0, 1], true) ? (bool) $value : $value,
                'int' => (int) $value,
                default => (str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value).'+00',
            };
            is_object($row) ? $row->{$name} = $value : $row[$name] = $value;
        }

        return $row;
    }

    /** @return array<int, array{0: string, 1: string}> */
    private function casts(): array
    {
        if ($this->casts !== null) {
            return $this->casts;
        }
        $this->casts = $this->last = [];
        for ($i = 0, $n = $this->columnCount(); $i < $n; $i++) {
            $meta = $this->getColumnMeta($i);
            $this->last[$meta['name']] = $i;
            $kind = match ($meta['native_type'] ?? '') {
                'TINY' => $meta['len'] === 1 ? 'bool' : null,
                'LONG' => $meta['len'] === 1 ? 'flag' : null, // a comparison in the select list; real int columns are longer
                'DATETIME' => 'moment',
                'NEWDECIMAL' => $meta['precision'] === 0 && $meta['len'] > 20 ? 'int' : null, // sum() of whole numbers
                default => null,
            };
            if ($kind !== null) {
                $this->casts[$i] = [$meta['name'], $kind];
            }
        }

        return $this->casts;
    }
}
