<?php

namespace Tests\Feature\Ai;

use App\Models\Order\Order;
use App\Services\Ai\AiPayloadBuilder;
use App\Services\Ai\PromptRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsAiFixtures;
use Tests\TestCase;

/** The AI sees the last two earlier released values of the same patient, as "days before", never with a date, order number or name. */
class AiTrendPayloadTest extends TestCase
{
    use BuildsAiFixtures, RefreshDatabase;

    public function test_earlier_released_values_are_sent_as_days_before_without_dates(): void
    {
        $lab = $this->bootAi();
        $now = $this->aiOrder($lab);
        $this->earlier($lab, $now, '10.1', 45, 'approved');
        $this->earlier($lab, $now, '8.9', 90, 'approved');
        $this->earlier($lab, $now, '7.0', 120, 'approved');   // only the last two
        $this->earlier($lab, $now, '3.3', 10, 'entered', released: false);     // not approved yet
        $this->earlier($lab, $now, '5.5', 20, 'approved', released: false); // approved, but the patient has no report of it: the printed text must match the printed columns

        $payload = $this->inLab($lab, fn () => app(AiPayloadBuilder::class)->build($now['order']->refresh()));
        $rows = collect($payload->data['results'])->keyBy('name');
        $hb = collect($payload->data['results'])->first(fn ($r) => $r['value'] === '7.9');

        $this->assertSame(['10.1', '8.9'], array_column($hb['previous'], 'value'));
        $this->assertSame([45, 90], array_column($hb['previous'], 'days_before'));
        $this->assertSame([], collect($payload->data['results'])->first(fn ($r) => $r['value'] === '92')['previous']);
        $json = json_encode($payload->data);
        $this->assertStringNotContainsString(now()->subDays(45)->format('Y-m-d'), $json);
        $this->assertStringNotContainsString('OLD-', $json);
        $this->assertNotEmpty($rows);
        $this->assertStringContainsString('days_before', app(PromptRepository::class)->get(config('ai.prompt_version')));
    }

    private function earlier(array $lab, array $now, string $value, int $daysAgo, string $status, bool $released = true): void
    {
        $this->asSystem(function () use ($lab, $now, $value, $daysAgo, $status, $released) {
            $order = Order::factory()->forBranch($lab['branch'])->create(['patient_id' => $now['patient']->id, 'order_no' => 'OLD-'.$daysAgo, 'ordered_at' => $now['order']->refresh()->ordered_at->copy()->subDays($daysAgo)]);
            $item = $this->makeOrderItem($lab, $now['patient'], $lab['hb'], $order);
            $this->ins('results', ['company_id' => $lab['company']->id, 'order_item_id' => $item->id, 'parameter_id' => $lab['params']['hb'], 'value_numeric' => $value, 'unit_snapshot' => 'g/dL', 'flag' => 'low', 'status' => $status,
                'entered_by' => $lab['tech']->id, 'entered_at' => now()] + ($status === 'approved' ? ['approved_by' => $lab['owner']->id, 'approved_at' => now(), 'verified_by' => $lab['owner']->id, 'verified_at' => now()] : []));

            if ($released) {
                $report = $this->ins('reports', ['company_id' => $lab['company']->id, 'order_id' => $order->id, 'version' => 1, 'status' => 'final', 'generated_by' => $lab['owner']->id, 'generated_at' => now(), 'signed_by' => $lab['owner']->id, 'signed_at' => now(), 'released_at' => now(), 'report_no' => 'OLD-'.$daysAgo, 'pdf_disk' => 'phi', 'pdf_path' => 'x', 'pdf_sha256' => str_repeat('a', 64)]);
                DB::table('report_items')->insert(['company_id' => $lab['company']->id, 'report_id' => $report, 'order_item_id' => $item->id]);
            }
        });
    }
}
