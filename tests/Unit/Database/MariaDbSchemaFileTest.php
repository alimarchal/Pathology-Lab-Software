<?php

namespace Tests\Unit\Database;

use PHPUnit\Framework\TestCase;

/** The MariaDB schema is a written file: these fail when someone adds a migration or a trigger and forgets it. */
class MariaDbSchemaFileTest extends TestCase
{
    private const DIR = __DIR__.'/../../../database/';

    public function test_every_migration_is_in_the_mariadb_schema(): void
    {
        $schema = (string) file_get_contents(self::DIR.'schema/mariadb-schema.sql');
        $missing = array_filter(
            array_map(fn (string $f) => basename($f, '.php'), glob(self::DIR.'migrations/*.php') ?: []),
            fn (string $name) => ! str_contains($schema, "'{$name}'"),
        );

        $this->assertSame([], array_values($missing), 'Run: php artisan db:mariadb-schema (docs/database-mariadb.md)');
    }

    public function test_the_schema_ends_with_the_current_triggers(): void
    {
        $this->assertStringEndsWith((string) file_get_contents(self::DIR.'schema/mariadb-triggers.sql'), (string) file_get_contents(self::DIR.'schema/mariadb-schema.sql'), 'Run: php artisan db:mariadb-schema');
    }
}
