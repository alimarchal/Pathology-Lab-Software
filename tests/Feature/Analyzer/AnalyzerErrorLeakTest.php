<?php

namespace Tests\Feature\Analyzer;

use App\Services\Results\SheetLoader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\BuildsAnalyzerWorld;
use Tests\TestCase;

/** Security review 2: a failed message keeps only an error code; the exception detail goes to the server log. */
class AnalyzerErrorLeakTest extends TestCase
{
    use BuildsAnalyzerWorld, RefreshDatabase;

    public function test_internal_error_text_is_not_stored_or_shown(): void
    {
        $this->bootAnalyzer('auto_import_direct');
        $this->mock(SheetLoader::class, fn ($m) => $m->shouldReceive('load')->andThrow(new \RuntimeException('SQLSTATE[42P01]: relation "secret_table" does not exist in /var/www/app/Internal.php')));
        Log::spy();

        $r = $this->send($this->hl7([['HGB', '145', 'N', 'F']]));

        $row = $this->asSystem(fn () => DB::table('analyzer_messages')->first(['status', 'error']));
        $this->assertSame('failed', $row->status);
        $this->assertSame('processing_failed', $row->error);
        $this->assertStringNotContainsString('secret_table', $r->getContent());
        $this->assertStringNotContainsString('/var/www', (string) $row->error);
        Log::shouldHaveReceived('error')->withArgs(fn ($m, $ctx = []) => $m === 'analyzer.message_failed' && str_contains($ctx['detail'] ?? '', 'secret_table'))->once();
    }
}
