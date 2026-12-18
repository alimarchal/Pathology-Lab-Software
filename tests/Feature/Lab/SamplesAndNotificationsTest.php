<?php

namespace Tests\Feature\Lab;

use App\Notifications\StockAlert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BuildsLabFixtures;
use Tests\Support\CountsQueries;
use Tests\TestCase;

class SamplesAndNotificationsTest extends TestCase
{
    use BuildsLabFixtures, CountsQueries, RefreshDatabase;

    private array $lab;

    private string $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootLab();
        $this->lab['phleb'] = $this->staff($this->lab, 'Phlebotomist');
        $this->openShift($this->lab);
        $this->order = $this->as($this->lab['reception'])->postJson('/lab/orders', ['patient_id' => $this->patient($this->lab)->id, 'items' => [['type' => 'test', 'id' => $this->lab['hb']->id], ['type' => 'test', 'id' => $this->lab['glu']->id]]])->assertCreated()->json('data.order.id');
    }

    private function samples(): array
    {
        return $this->asSystem(fn () => DB::table('samples')->where('order_id', $this->order)->orderBy('barcode')->get()->all());
    }

    private function reason(bool $recollect = true): string
    {
        return $this->asSystem(fn () => $this->ins('rejection_reasons', ['company_id' => $this->lab['company']->id, 'code' => 'H'.random_int(1, 99999), 'name' => 'Haemolysed', 'requires_recollection' => $recollect]));
    }

    public function test_collect_then_receive_moves_the_tube_and_its_lines(): void
    {
        $s = $this->samples()[0];
        $this->assertSame('pending', $s->status);
        $this->as($this->lab['phleb'])->postJson("/lab/samples/{$s->id}/collect")->assertOk()->assertJsonPath('data.status', 'collected');
        $this->as($this->lab['phleb'])->postJson("/lab/samples/{$s->id}/collect")->assertStatus(409); // not twice
        $this->as($this->lab['tech'])->postJson("/lab/samples/{$s->id}/receive")->assertOk()->assertJsonPath('data.status', 'received');
        $this->assertContains('in_progress', $this->asSystem(fn () => DB::table('order_items')->where('order_id', $this->order)->pluck('status')->all()));
    }

    public function test_permissions_are_enforced_per_action(): void
    {
        $s = $this->samples()[0];
        $this->as($this->lab['path'])->postJson("/lab/samples/{$s->id}/collect")->assertForbidden();
        $this->as($this->lab['phleb'])->postJson("/lab/samples/{$s->id}/receive")->assertForbidden();
    }

    public function test_rejecting_requires_a_reason_creates_a_replacement_and_notifies_collectors(): void
    {
        $s = $this->samples()[0];
        $this->as($this->lab['phleb'])->postJson("/lab/samples/{$s->id}/collect")->assertOk();
        $this->as($this->lab['manager'])->postJson("/lab/samples/{$s->id}/reject", [])->assertStatus(422);

        $r = $this->as($this->lab['manager'])->postJson("/lab/samples/{$s->id}/reject", ['rejection_reason_id' => $this->reason(), 'note' => 'hemolysis 3+'])->assertOk();
        $this->assertSame('rejected', $r->json('data.sample.status'));
        $new = $r->json('data.replacement');
        $this->assertNotNull($new);
        $this->assertNotSame($s->barcode, $new['barcode']);
        $this->assertSame('pending', $new['status']);
        $this->assertSame(1, $this->asSystem(fn () => DB::table('notifications')->where('notifiable_id', $this->lab['phleb']->id)->whereRaw("data ->> 'event' = 'sample_rejected'")->count()));
        $this->assertSame(0, $this->asSystem(fn () => DB::table('notifications')->where('notifiable_id', $this->lab['manager']->id)->whereRaw("data ->> 'event' = 'sample_rejected'")->count()), 'the actor is not notified');
    }

    public function test_reject_without_recollection_leaves_no_replacement_and_cannot_repeat(): void
    {
        $s = $this->samples()[0];
        $id = $this->reason(false);
        $this->as($this->lab['manager'])->postJson("/lab/samples/{$s->id}/reject", ['rejection_reason_id' => $id])->assertOk()->assertJsonPath('data.replacement', null);
        $this->as($this->lab['manager'])->postJson("/lab/samples/{$s->id}/reject", ['rejection_reason_id' => $id])->assertStatus(409);
    }

    public function test_bulk_receive_reports_each_tube_separately_and_barcode_lookup_returns_patient_and_tests(): void
    {
        $all = $this->samples();
        foreach ($all as $s) {
            $this->as($this->lab['phleb'])->postJson("/lab/samples/{$s->id}/collect")->assertOk();
        }
        $codes = array_merge(array_map(fn ($s) => $s->barcode, $all), ['NOPE-123']);
        $r = $this->as($this->lab['tech'])->postJson('/lab/samples/receive-bulk', ['barcodes' => $codes])->assertOk();
        $this->assertCount(count($all), $r->json('data.received'));
        $this->assertSame('not_found', $r->json('data.failed.0.reason'));

        $look = $this->as($this->lab['tech'])->getJson('/lab/samples/barcode/'.$all[0]->barcode)->assertOk()->json('data');
        $this->assertSame($this->order, $look['order']['id']);
        $this->assertNotEmpty($look['tests']);
        $this->as($this->lab['tech'])->getJson('/lab/samples/barcode/NOSUCHTUBE')->assertNotFound();
    }

    public function test_sample_index_filters_and_unknown_filters_are_refused(): void
    {
        $this->as($this->lab['tech'])->getJson('/lab/samples?filter[status]=pending')->assertOk();
        $this->as($this->lab['tech'])->getJson('/lab/samples?filter[barcode]='.$this->samples()[0]->barcode)->assertOk()->assertJsonCount(1, 'samples.data');
        $this->as($this->lab['tech'])->getJson('/lab/samples?filter[password]=x')->assertStatus(400);
    }

    public function test_worklist_stays_within_a_small_query_budget(): void
    {
        $this->as($this->lab['tech']);
        // Nine fixed queries: per-user permission denies, modules, permissions, roles, branches,
        // transfer check, count, list, departments. The guard is against queries that grow with data.
        $this->assertQueryCountAtMost(9, fn () => $this->getJson('/lab/worklist')->assertOk());
    }

    public function test_tubes_of_another_lab_are_invisible(): void
    {
        $s = $this->samples()[0];
        $other = $this->bootLab('Other Lab');
        $other['tech'] = $this->staff($other, 'Technician');
        $this->as($other['tech'])->postJson("/lab/samples/{$s->id}/receive")->assertNotFound();
        $this->as($other['tech'])->getJson("/lab/samples/barcode/{$s->barcode}")->assertNotFound();
    }

    // ---------------------------------------------------------------- notifications

    private function notify(string $event = 'stock_alert'): void
    {
        $this->asSystem(fn () => $this->lab['tech']->notify(new StockAlert((string) Str::uuid(), 'Reagent X', 'low_stock')));
    }

    public function test_unread_count_poll_mark_read_and_isolation(): void
    {
        $this->asSystem(fn () => DB::table('notifications')->where('notifiable_id', $this->lab['tech']->id)->delete());
        $this->notify();
        $this->notify();
        $r = $this->as($this->lab['tech'])->getJson('/lab/notifications/unread-count')->assertOk();
        $this->assertSame(2, $r->json('data.unread'));
        $this->assertFalse($r->json('data.realtime'));
        $this->as($this->lab['reception'])->getJson('/lab/notifications/unread-count')->assertJsonPath('data.unread', 0);

        $list = $this->as($this->lab['tech'])->getJson('/lab/notifications?filter[unread]=1&filter[event]=stock_alert')->assertOk()->json('notifications.data');
        $this->assertCount(2, $list);
        $this->as($this->lab['reception'])->postJson('/lab/notifications/read', ['ids' => [$list[0]['id']]])->assertOk()->assertJsonPath('data.marked', 0);
        $this->as($this->lab['tech'])->postJson('/lab/notifications/read', ['ids' => [$list[0]['id']]])->assertJsonPath('data.marked', 1);
        $this->as($this->lab['tech'])->getJson('/lab/notifications/unread-count')->assertJsonPath('data.unread', 1);
        $this->as($this->lab['tech'])->postJson('/lab/notifications/read', [])->assertJsonPath('data.marked', 1);
        $this->as($this->lab['tech'])->getJson('/lab/notifications/unread-count')->assertJsonPath('data.unread', 0);
    }

    public function test_preferences_default_save_and_are_honoured_when_dispatching(): void
    {
        $this->asSystem(fn () => DB::table('notifications')->where('notifiable_id', $this->lab['tech']->id)->delete());
        $prefs = $this->as($this->lab['tech'])->getJson('/lab/notifications/preferences')->assertOk()->json('data');
        $this->assertTrue($prefs['stock_alert']['in_app']);
        $this->assertArrayHasKey('critical_result', $prefs);

        $this->as($this->lab['tech'])->putJson('/lab/notifications/preferences', ['preferences' => ['stock_alert' => ['in_app' => false], 'bogus_event' => ['in_app' => true]]])->assertOk()->assertJsonPath('data.stock_alert.in_app', false);
        $this->notify();
        $this->assertSame(0, $this->asSystem(fn () => DB::table('notifications')->where('notifiable_id', $this->lab['tech']->id)->count()), 'muted event stores nothing');

        $this->as($this->lab['tech'])->putJson('/lab/notifications/preferences', ['preferences' => ['stock_alert' => ['in_app' => true]]])->assertOk();
        $this->notify();
        $this->assertSame(1, $this->asSystem(fn () => DB::table('notifications')->where('notifiable_id', $this->lab['tech']->id)->count()));
    }

    public function test_reminder_command_notifies_once_per_subject_per_day(): void
    {
        $this->asSystem(function () {
            DB::table('cashier_shifts')->where('user_id', $this->lab['reception']->id)->update(['opened_at' => now()->subHours(30)]);
            DB::table('notifications')->delete();
        });
        Artisan::call('lab:notify-reminders');
        $count = fn () => $this->asSystem(fn () => DB::table('notifications')->where('notifiable_id', $this->lab['reception']->id)->whereRaw("data ->> 'event' = 'shift_reminder'")->count());
        $this->assertSame(1, $count());
        Artisan::call('lab:notify-reminders');
        $this->assertSame(1, $count());
    }
}
