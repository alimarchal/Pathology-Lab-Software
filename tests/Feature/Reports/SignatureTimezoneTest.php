<?php

namespace Tests\Feature\Reports;

use App\Services\Reports\ReportEngine;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsReportFixtures;
use Tests\TestCase;

/** The "verified and signed on" time must use the lab's own zone, the same as the header. */
class SignatureTimezoneTest extends TestCase
{
    use BuildsReportFixtures, RefreshDatabase;

    public function test_signature_time_is_shown_in_the_labs_timezone(): void
    {
        Storage::fake(config('lab.phi_disk', 'phi'));
        $lab = $this->createLab('Karachi Lab');
        $this->asSystem(fn () => DB::table('companies')->where('id', $lab['company']->id)->update(['timezone' => 'Asia/Karachi']));

        $x = $this->finalReport($lab);
        $signedUtc = DB::table('report_signers')->where('report_id', $x['report']->id)->orderBy('sort_order')->value('signed_at');
        $expected = CarbonImmutable::parse($signedUtc, 'UTC')->setTimezone('Asia/Karachi')->format('d-M-Y H:i');

        $doc = $this->inLab($lab, fn () => app(ReportEngine::class)->render($x['order'], ['report_id' => $x['report']->id])['doc']);

        $this->assertSame($expected, $doc['signers'][0]['signed_at']);
    }
}
