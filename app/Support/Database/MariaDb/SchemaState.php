<?php

namespace App\Support\Database\MariaDb;

use Illuminate\Database\Connection as BaseConnection;
use Illuminate\Database\Schema\MySqlSchemaState;
use RuntimeException;

/** `php artisan migrate` on an empty MariaDB database loads database/schema/mariadb-schema.sql over the connection itself (no client program needed). */
final class SchemaState extends MySqlSchemaState
{
    public function dump(BaseConnection $connection, $path)
    {
        throw new RuntimeException('The MariaDB schema is written from PostgreSQL: php artisan db:mariadb-schema.');
    }

    public function load($path)
    {
        $pdo = $this->connection->getPdo();
        $pdo->exec('SET foreign_key_checks = 0');
        try {
            foreach (explode("\n".SchemaExporter::SEPARATOR."\n", (string) file_get_contents($path)) as $statement) {
                $statement = trim(preg_replace('/\A(\s*--[^\n]*\n)+/', '', $statement));
                if ($statement !== '') {
                    $pdo->exec($statement);
                }
            }
        } finally {
            $pdo->exec('SET foreign_key_checks = 1');
        }
    }
}
