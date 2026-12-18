<?php

namespace Tests\Feature\Analyzer;

use App\Models\Inventory\Instrument;
use App\Services\Analyzer\DropFolder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

/** Security review 2: the drop folder is keyed by a hash of the whole company id and carries an ownership marker. */
class DropFolderIsolationTest extends TestCase
{
    use BuildsLabFixtures, RefreshDatabase;

    private function instrument(string $companyId, string $code = 'cbc-1'): Instrument
    {
        $i = new Instrument;
        $i->forceFill(['company_id' => $companyId, 'code' => $code]);

        return $i;
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['analyzer.drop_root' => sys_get_temp_dir().'/dropiso-'.bin2hex(random_bytes(4))]);
    }

    public function test_companies_sharing_an_eight_char_uuid_prefix_get_different_folders(): void
    {
        $a = '0190aaaa-1111-7000-8000-000000000001';
        $b = '0190aaaa-2222-7000-8000-000000000002';
        $this->assertSame(substr($a, 0, 8), substr($b, 0, 8));
        $this->assertNotSame(DropFolder::inbox($this->instrument($a)), DropFolder::inbox($this->instrument($b)));
    }

    public function test_a_foreign_ownership_marker_fails_closed(): void
    {
        $a = (string) Str::uuid7();
        $b = (string) Str::uuid7();
        $ia = $this->instrument($a);
        DropFolder::ensure($ia);
        $this->assertSame($a, trim((string) file_get_contents(DropFolder::base($ia).'/.company-owner')));
        $this->assertTrue(DropFolder::usable($ia));

        file_put_contents(DropFolder::base($ia).'/.company-owner', $b);
        file_put_contents(DropFolder::inbox($ia).'/x.hl7', 'MSH|^~\&|');
        $this->assertFalse(DropFolder::usable($ia));
        $this->assertNull(DropFolder::read($ia, 'x.hl7'));
        $this->expectException(\RuntimeException::class);
        DropFolder::ensure($ia);
    }

    public function test_a_legacy_folder_is_moved_only_when_provably_ours(): void
    {
        $a = (string) Str::uuid7();
        $ia = $this->instrument($a);
        $legacy = rtrim((string) config('analyzer.drop_root'), '/').'/'.substr(str_replace('-', '', $a), 0, 8).'/cbc-1';
        mkdir($legacy.'/inbox', 0770, true);
        file_put_contents($legacy.'/inbox/keep.hl7', 'x');

        $this->assertFileExists(DropFolder::inbox($ia).'/keep.hl7');
        $this->assertDirectoryDoesNotExist($legacy);

        // a legacy folder marked for somebody else is never adopted
        $c = (string) Str::uuid7();
        $ic = $this->instrument($c, 'xr-2');
        $legacy2 = rtrim((string) config('analyzer.drop_root'), '/').'/'.substr(str_replace('-', '', $c), 0, 8).'/xr-2';
        mkdir($legacy2.'/inbox', 0770, true);
        file_put_contents($legacy2.'/.company-owner', (string) Str::uuid7());
        DropFolder::base($ic);
        $this->assertDirectoryExists($legacy2);
        $this->assertDirectoryDoesNotExist(DropFolder::base($ic));
    }
}
