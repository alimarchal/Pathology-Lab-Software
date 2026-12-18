<?php

namespace Tests\Feature\Notifications;

use App\Events\Lab\NotificationPushed;
use App\Models\Order\Order;
use App\Services\Results\ResultEntryService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\BuildsMultiBranchWorld;
use Tests\TestCase;

/** Real-time adapter (off by default, never breaks the flow) and the transfer / processing-branch notifications. */
class RealtimeAndTransferNotificationsTest extends TestCase
{
    use BuildsMultiBranchWorld, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildWorld();
    }

    private function inbox(string $userId, string $event): int
    {
        return DB::table('notifications')->where('notifiable_id', $userId)->where('data->event', $event)->count();
    }

    private function send(string $k = 'A'): string
    {
        return $this->as($this->w[$k]['tech'][1])->postJson('/lab/transfers', [
            'barcodes' => $this->w[$k]['d'][1]['barcodes'], 'to_branch_id' => $this->w[$k]['br'][2]->id, 'courier' => 'Rider', 'temperature_note' => '2-8 C', 'reason' => 'Special',
        ])->assertCreated()->json('data.manifest_no');
    }

    private function eventKeys(string $userId): array
    {
        return DB::table('notifications')->where('notifiable_id', $userId)->get()->map(fn ($r) => json_decode($r->data, true)['event'] ?? $r->type)->all();
    }

    public function test_sending_a_manifest_tells_the_receiving_branch_and_refusing_tells_the_sender_only_in_this_company(): void
    {
        Event::fake([NotificationPushed::class]);
        $bBefore = DB::table('notifications')->where('company_id', $this->w['B']['company']->id)->count();
        $this->send();

        $recv = $this->w['A']['tech'][2]->id;
        $this->assertContains('sample_transfer_sent', $this->eventKeys($recv));
        $this->assertNotContains('sample_transfer_sent', $this->eventKeys($this->w['A']['tech'][1]->id), 'the actor is not told about their own action');
        $this->assertNotContains('sample_transfer_sent', $this->eventKeys($this->w['B']['tech'][2]->id), 'another company never hears about it');
        $this->assertSame($bBefore, DB::table('notifications')->where('company_id', $this->w['B']['company']->id)->count());

        $tid = DB::table('sample_transfers')->where('company_id', $this->w['A']['company']->id)->value('id');
        $this->as($this->w['A']['tech'][2])->postJson("/lab/transfers/{$tid}/reject", ['note' => 'tube leaked'])->assertOk();

        $this->assertContains('sample_transfer_refused', $this->eventKeys($this->w['A']['tech'][1]->id));
        $this->assertNotContains('sample_transfer_refused', $this->eventKeys($recv));
        $this->assertSame($bBefore, DB::table('notifications')->where('company_id', $this->w['B']['company']->id)->count());

        Event::assertNotDispatched(NotificationPushed::class);
    }

    public function test_realtime_is_off_by_default_and_on_it_pushes_a_twin_event_without_phi(): void
    {
        $this->assertFalse(config('lab.realtime'));

        config(['lab.realtime' => true, 'broadcasting.default' => 'log']);
        Event::fake([NotificationPushed::class]);
        $this->send();

        Event::assertDispatched(NotificationPushed::class, fn ($e) => $e->userId === $this->w['A']['tech'][2]->id && $e->event === 'sample_transfer_sent'
            && $e->companyId === $this->w['A']['company']->id && ! str_contains(json_encode($e->data), $this->w['A']['patient']->name ?? '@@none@@'));
        Event::assertNotDispatched(NotificationPushed::class, fn ($e) => $e->companyId !== $this->w['A']['company']->id);
    }

    public function test_realtime_needs_a_broadcast_connection_and_a_broken_broadcaster_never_breaks_the_flow(): void
    {
        config(['lab.realtime' => true, 'broadcasting.default' => 'null']);
        Event::fake([NotificationPushed::class]);
        $this->send();
        Event::assertNotDispatched(NotificationPushed::class);
    }

    public function test_a_broadcaster_that_throws_is_swallowed_and_the_stored_notification_stays(): void
    {
        config(['lab.realtime' => true, 'broadcasting.default' => 'log']);
        Event::listen(NotificationPushed::class, function () {
            throw new \RuntimeException('reverb down');
        });
        $this->send();

        $this->assertSame(1, $this->inbox($this->w['A']['tech'][2]->id, 'sample_transfer_sent'));
        $this->assertSame(1, DB::table('sample_transfers')->where('status', 'in_transit')->where('company_id', $this->w['A']['company']->id)->distinct()->count('manifest_no'));
    }

    public function test_result_ready_reaches_the_processing_branch_of_a_received_tube(): void
    {
        $this->send();
        $bBefore = DB::table('notifications')->where('company_id', $this->w['B']['company']->id)->count();
        $this->as($this->w['A']['tech'][2])->postJson('/lab/transfers/receive', ['barcodes' => $this->w['A']['d'][1]['barcodes']])->assertOk();

        $orderId = $this->w['A']['d'][1]['order'];
        $by = $this->w['A']['tech'][1];
        app(CurrentTenant::class)->runAs($this->w['A']['company']->id, $this->w['A']['br'][1]->id, function () use ($orderId, $by) {
            $order = Order::query()->findOrFail($orderId);
            $svc = app(ResultEntryService::class);
            $m = new \ReflectionMethod($svc, 'notifyProcessingBranches');
            $m->invoke($svc, $order, 3, 'approve', $by);
        });

        // approvers at the processing branch (branch 2) hear about it; branch 1's own people were told by the normal notification
        $hit = DB::table('notifications')->where('company_id', $this->w['A']['company']->id)->get()->filter(fn ($r) => (json_decode($r->data, true)['event'] ?? '') === 'result_ready_processing');
        $this->assertContains($this->w['A']['path'][2]->id, $hit->pluck('notifiable_id')->all());
        foreach ($hit as $r) {
            $this->assertNotSame($by->id, $r->notifiable_id);
            $this->assertStringNotContainsString('patient', strtolower($r->data));
        }
        $this->assertSame($bBefore, DB::table('notifications')->where('company_id', $this->w['B']['company']->id)->count());
    }
}
