<?php

namespace Tests\Feature\Ops;

use Tests\TestCase;

/**
 * Installations run only the migrations they have not run yet, in file-name order. A new migration that sorts BEFORE one an installation
 * already ran would be applied out of order on some servers and in order on others. docs/migration-baseline.txt lists what shipped
 * (bin/update-migration-baseline.sh); everything not in it must sort after its newest entry.
 */
class MigrationOrderTest extends TestCase
{
    /** @return list<string> */
    private function files(): array
    {
        $names = array_map('basename', glob(database_path('migrations/*.php')) ?: []);
        sort($names, SORT_STRING);

        return $names;
    }

    /** @return list<string> */
    private function baseline(): array
    {
        return array_values(array_filter(array_map('trim', file(base_path('docs/migration-baseline.txt')) ?: [])));
    }

    public function test_migration_file_names_are_unique_and_the_baseline_is_sorted_and_unique(): void
    {
        $files = $this->files();
        $this->assertSame($files, array_values(array_unique($files)));

        $classes = [];
        foreach ($files as $f) {
            $this->assertMatchesRegularExpression('/^\d{4}_\d{2}_\d{2}_\d{6}_[a-z0-9_]+\.php$/', $f, "{$f}: name must be YYYY_MM_DD_NNNNNN_snake_case.php");
            $classes[] = substr($f, 18);
        }
        $this->assertSame($classes, array_values(array_unique($classes)), 'two migrations share a description (Laravel derives the class from it)');

        $base = $this->baseline();
        $sorted = $base;
        sort($sorted, SORT_STRING);
        $this->assertSame($sorted, $base, 'docs/migration-baseline.txt must be sorted ascending (regenerate it with bin/update-migration-baseline.sh)');
        $this->assertSame($base, array_values(array_unique($base)));
    }

    public function test_no_released_migration_was_renamed_or_removed(): void
    {
        $missing = array_diff($this->baseline(), $this->files());
        $this->assertSame([], array_values($missing), 'A migration that shipped must never be renamed or deleted: servers have already recorded it. Add a new migration instead.');
    }

    public function test_every_new_migration_sorts_after_the_newest_released_one(): void
    {
        $base = $this->baseline();
        $this->assertNotEmpty($base);
        $newest = end($base);
        $new = array_values(array_diff($this->files(), $base));

        foreach ($new as $f) {
            $this->assertGreaterThan($newest, $f, "{$f} sorts before the newest released migration ({$newest}). Rename it so it sorts after, or it will run out of order on installed servers.");
        }
    }
}
