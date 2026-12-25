<?php

namespace App\Support\Database;

use Illuminate\Support\Facades\DB;

/** Which database engine the application runs on. Ask only where the SQL translator cannot help (server catalogs, client programs). */
final class Engine
{
    public static function isMariaDb(?string $connection = null): bool
    {
        return DB::connection($connection)->getDriverName() === 'mariadb';
    }

    /** The lower-cased column as the index has it, for searches that must not read every row. Only for columns with such an index. */
    public static function lower(string $column): string
    {
        return self::isMariaDb() ? "k_lower_{$column}" : "lower({$column})";
    }

    /**
     * An optional id as the unique indexes see it (NULL counts as the zero id), in the form each engine finds through the index. It matters for
     * FOR UPDATE: without the index MariaDB would lock every row it reads on the way. The `k_` columns are written by SchemaExporter.
     */
    public static function optionalId(string $column): string
    {
        return self::isMariaDb() ? "k_{$column}" : "COALESCE({$column}, '00000000-0000-0000-0000-000000000000'::uuid)";
    }
}
