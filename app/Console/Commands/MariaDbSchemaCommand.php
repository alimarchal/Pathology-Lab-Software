<?php

namespace App\Console\Commands;

use App\Support\Database\MariaDb\SchemaExporter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class MariaDbSchemaCommand extends Command
{
    protected $signature = 'db:mariadb-schema {--connection=pgsql : A PostgreSQL database that is migrated but not seeded}';

    protected $description = 'Write database/schema/mariadb-schema.sql from the PostgreSQL migrations (run it after adding a migration)';

    public function handle(): int
    {
        $connection = DB::connection($this->option('connection'));
        if ($connection->getDriverName() !== 'pgsql') {
            $this->error('The schema is read from PostgreSQL.');

            return self::FAILURE;
        }
        $separator = "\n".SchemaExporter::SEPARATOR."\n";
        $exporter = new SchemaExporter($connection);
        $statements = $exporter->statements();
        $file = "-- Written by `php artisan db:mariadb-schema` from the PostgreSQL migrations. Do not edit by hand; triggers live in mariadb-triggers.sql.\n"
            .implode($separator, $statements).$separator.file_get_contents(database_path('schema/mariadb-triggers.sql'));
        file_put_contents(database_path('schema/mariadb-schema.sql'), $file);
        $lines = collect($exporter->nullable())->map(fn (array $c, string $t) => "    '{$t}' => ['".implode("', '", $c)."'],")->implode("\n");
        file_put_contents(database_path('schema/mariadb-nullable.php'), "<?php\n\n// Written by `php artisan db:mariadb-schema`: columns that may be NULL. Read by App\\Support\\Database\\MariaDb\\QueryGrammar.\nreturn [\n{$lines}\n];\n");
        $this->info(count($statements).' statements and the triggers written.');

        return self::SUCCESS;
    }
}
