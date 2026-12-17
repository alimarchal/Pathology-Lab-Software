<?php

namespace Tests\Feature\Results;

use App\Models\Result\AnalyzerMessage;
use App\Models\Result\AnalyzerReviewItem;
use App\Models\Result\Result;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\AssertsPostgresRejects;
use Tests\TestCase;

/** Raw analyzer messages and the human review queue. */
class AnalyzerStoreTest extends TestCase
{
    use AssertsPostgresRejects, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->createLab('Analyzer Lab');
    }

    private function message(array $attrs = []): AnalyzerMessage
    {
        return $this->asSystem(fn () => AnalyzerMessage::factory()->state(['company_id' => $this->lab['company']->id, 'branch_id' => $this->lab['branch']->id])->create($attrs))->refresh();
    }

    public function test_raw_payload_is_encrypted_at_rest_but_readable_through_the_model(): void
    {
        $m = $this->message(['payload' => 'P|1||MRN-0001|DOE^JOHN']);

        $raw = DB::table('analyzer_messages')->where('id', $m->id)->value('payload');
        $this->assertStringNotContainsString('DOE', $raw);
        $this->assertStringNotContainsString('MRN-0001', $raw);

        $this->actingAs($this->lab['owner']);
        $this->assertSame('P|1||MRN-0001|DOE^JOHN', AnalyzerMessage::query()->findOrFail($m->id)->payload);
        $this->assertArrayNotHasKey('payload', AnalyzerMessage::query()->findOrFail($m->id)->toArray());
    }

    public function test_redelivery_of_the_same_message_is_idempotent_per_instrument(): void
    {
        $m = $this->message(['payload_sha256' => hash('sha256', 'same')]);

        $this->assertPgRejects(fn () => $this->asSystem(fn () => AnalyzerMessage::factory()->state(['company_id' => $this->lab['company']->id, 'branch_id' => $this->lab['branch']->id, 'instrument_id' => $m->instrument_id])->create(['payload_sha256' => hash('sha256', 'same')])), 'analyzer_messages_dedupe_uq');
    }

    public function test_review_queue_flow_and_state_rules(): void
    {
        $m = $this->message();
        $item = $this->asSystem(fn () => AnalyzerReviewItem::factory()->state(['company_id' => $this->lab['company']->id, 'branch_id' => $this->lab['branch']->id, 'analyzer_message_id' => $m->id, 'instrument_id' => $m->instrument_id])->create())->refresh();
        $this->assertSame('pending', $item->status);

        // accepted needs the result it produced; resolved rows need resolver + time
        $this->assertPgRejects(fn () => DB::table('analyzer_review_queue')->where('id', $item->id)->update(['status' => 'accepted', 'resolved_at' => now(), 'resolved_by' => $this->lab['owner']->id]), 'analyzer_review_queue_check');
        $this->assertPgRejects(fn () => DB::table('analyzer_review_queue')->where('id', $item->id)->update(['status' => 'rejected']), 'analyzer_review_queue_check');

        $result = $this->asSystem(fn () => Result::factory()->state(['company_id' => $this->lab['company']->id, 'order_item_id' => $this->makeOrderItem($this->lab)->id, 'parameter_id' => $this->makeParameter($this->lab)->id])->create(['source' => 'analyzer', 'instrument_id' => $m->instrument_id, 'analyzer_message_id' => $m->id, 'instrument_run_id' => 'RUN-7', 'value_text' => '5.4']));
        DB::table('analyzer_review_queue')->where('id', $item->id)->update(['status' => 'accepted', 'resolved_at' => now(), 'resolved_by' => $this->lab['owner']->id, 'resolved_result_id' => $result->id]);

        $this->actingAs($this->lab['owner']);
        $this->assertSame(0, AnalyzerReviewItem::query()->where('status', 'pending')->count());
        $this->assertSame($result->id, $m->results()->sole()->id);
    }

    public function test_messages_are_company_and_branch_scoped(): void
    {
        $this->message();
        $other = $this->createLab('Other');

        $this->actingAs($other['owner']);
        $this->assertSame(0, AnalyzerMessage::query()->count());

        $this->actingAs($this->lab['owner']);
        $this->assertSame(1, AnalyzerMessage::query()->count());

        // a second branch of the same company does not see the first branch's traffic
        $north = $this->asSystem(fn () => $this->lab['company']->branches()->create(['code' => 'N', 'name' => 'North']));
        app(CurrentTenant::class)->setBranchId($north->id);
        $this->assertSame(0, AnalyzerMessage::query()->count());
    }

    public function test_instrument_must_belong_to_the_same_company(): void
    {
        $other = $this->createLab('Other');
        $foreign = $this->message(); // lab's own
        $this->assertPgRejects(fn () => $this->asSystem(fn () => AnalyzerMessage::factory()->state(['company_id' => $other['company']->id, 'branch_id' => $other['branch']->id, 'instrument_id' => $foreign->instrument_id])->create()), 'violates foreign key');
    }
}
