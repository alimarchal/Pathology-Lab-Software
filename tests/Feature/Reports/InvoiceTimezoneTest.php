<?php

namespace Tests\Feature\Reports;

use App\Models\Billing\Invoice;
use App\Services\Reports\Print\PrintDataBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsReportFixtures;
use Tests\TestCase;

/** Invoice and receipt times are shown in the lab's own time zone, like the report header. */
class InvoiceTimezoneTest extends TestCase
{
    use BuildsReportFixtures, RefreshDatabase;

    public function test_invoice_and_receipt_times_use_the_lab_timezone(): void
    {
        $lab = $this->createLab('Karachi Invoice Lab');
        $this->asSystem(fn () => DB::table('companies')->where('id', $lab['company']->id)->update(['timezone' => 'Asia/Karachi']));
        $x = $this->orderWithApprovedCbc($lab);
        $id = $this->invoiceFor($lab, $x['order'], 1500);

        [$data, $receipt, $at] = $this->inLab($lab, function () use ($id) {
            $inv = Invoice::query()->findOrFail($id);
            $b = app(PrintDataBuilder::class);

            return [$b->invoice($inv), $b->receipt($inv, null), $inv->issued_at ?? $inv->created_at];
        });

        $this->assertSame(CarbonImmutable::parse($at)->setTimezone('Asia/Karachi')->format('H:i'), $data['time']);
        $this->assertSame(CarbonImmutable::now('Asia/Karachi')->format('d-M-Y H'), substr((string) $receipt['date'], 0, 14));
    }
}
