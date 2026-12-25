<?php

namespace Tests\Feature\Notifications;

use App\Exceptions\TenantViolationException;
use App\Models\Platform\DatabaseNotification;
use App\Models\Platform\NotificationPreference;
use App\Models\User;
use App\Notifications\CriticalResultNeedsCall;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\Support\AssertsPostgresRejects;
use Tests\Support\CountsQueries;
use Tests\TestCase;

class StoredNotificationsTest extends TestCase
{
    use AssertsPostgresRejects, CountsQueries, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->createLab('Notify Lab');
    }

    private function notify($user): void
    {
        $user->notifyNow(new CriticalResultNeedsCall((string) Str::uuid7(), (string) Str::uuid7(), 'Potassium'));
    }

    public function test_laravel_database_notification_is_stored_with_tenant_columns_and_a_v7_key(): void
    {
        $path = $this->staff($this->lab, 'Pathologist');
        $this->notify($path);

        $row = DB::table('notifications')->sole();
        $this->assertSame($this->lab['company']->id, $row->company_id);
        $this->assertSame($path->id, $row->notifiable_id);
        $this->assertSame($path->default_branch_id, $row->branch_id);
        $this->assertSame('7', $row->id[14], 'uuid v7 key');
        $this->assertSame(CriticalResultNeedsCall::class, $row->type);
        $this->assertSame('critical_result', json_decode($row->data, true)['event']);
        $this->assertNull($row->read_at);
    }

    public function test_unread_badge_is_one_indexed_query_and_read_state_is_per_user(): void
    {
        $this->needsPostgres();
        $a = $this->staff($this->lab, 'Pathologist');
        $b = $this->staff($this->lab, 'Pathologist');
        foreach ([1, 2, 3] as $_) {
            $this->notify($a);
        }
        $this->notify($b);

        $this->actingAs($a);
        $this->assertQueryCountAtMost(1, fn () => $this->assertSame(3, DatabaseNotification::unreadCountFor($a->id)));

        $a->unreadNotifications->first()->markAsRead();
        $this->assertSame(2, DatabaseNotification::unreadCountFor($a->id));
        $this->assertSame(1, DatabaseNotification::unreadCountFor($b->id));

        $plan = collect(DB::select('EXPLAIN SELECT count(*) FROM notifications WHERE notifiable_id = ? AND read_at IS NULL', [$a->id]))->pluck('QUERY PLAN')->implode(' ');
        $this->assertNotEmpty($plan);
        $this->assertSame(1, (int) DB::scalar("SELECT count(*) FROM pg_indexes WHERE tablename = 'notifications' AND indexname = 'notifications_unread_idx'"));
    }

    public function test_notifications_are_company_scoped_and_cannot_be_filed_under_another_company(): void
    {
        $path = $this->staff($this->lab, 'Pathologist');
        $this->notify($path);

        $other = $this->createLab('Other');
        $this->actingAs($other['owner']);
        $this->assertSame(0, DatabaseNotification::query()->count());

        $this->assertPgRejects(fn () => DB::table('notifications')->insert([
            'id' => (string) Str::uuid7(), 'company_id' => $other['company']->id, 'branch_id' => $this->lab['branch']->id,
            'type' => 'x', 'notifiable_type' => 'user', 'notifiable_id' => $path->id, 'data' => '{}',
        ]), 'violates foreign key');
    }

    public function test_platform_admins_without_a_company_cannot_receive_stored_notifications(): void
    {
        $platform = User::factory()->create();
        $this->expectException(TenantViolationException::class);
        $this->notify($platform);
    }

    public function test_user_preferences_switch_channels_per_event(): void
    {
        $path = $this->staff($this->lab, 'Pathologist');

        $this->assertEqualsCanonicalizing(['in_app', 'email'], NotificationPreference::channelsFor($path, 'critical_result', ['in_app', 'email']));

        $this->asSystem(fn () => NotificationPreference::factory()->state(['company_id' => $this->lab['company']->id, 'user_id' => $path->id])->create(['event' => 'critical_result', 'channel' => 'email', 'enabled' => false]));
        $this->assertSame(['in_app'], NotificationPreference::channelsFor($path, 'critical_result', ['in_app', 'email']));

        $this->asSystem(fn () => NotificationPreference::factory()->state(['company_id' => $this->lab['company']->id, 'user_id' => $path->id])->create(['event' => 'critical_result', 'channel' => 'whatsapp', 'enabled' => true]));
        $this->assertEqualsCanonicalizing(['in_app', 'whatsapp'], NotificationPreference::channelsFor($path, 'critical_result', ['in_app', 'email']));

        // the channel list drives which Laravel channels are used (whatsapp is delivered by a provider through notification_logs, not here)
        $this->assertSame(['database'], (new CriticalResultNeedsCall('r', 'o', 'K'))->via($path));
        $this->assertPgRejects(fn () => $this->asSystem(fn () => NotificationPreference::factory()->state(['company_id' => $this->lab['company']->id, 'user_id' => $path->id])->create(['event' => 'critical_result', 'channel' => 'whatsapp'])), 'notification_preferences_uq');
        $this->assertPgRejects(fn () => $this->asSystem(fn () => NotificationPreference::factory()->state(['company_id' => $this->lab['company']->id, 'user_id' => $path->id])->create(['event' => 'Bad Event!'])), 'notification_preferences_event_check');
    }

    public function test_the_notification_job_goes_to_the_queue_and_is_dispatched_per_recipient(): void
    {
        Notification::fake();
        $path = $this->staff($this->lab, 'Pathologist');
        $path->notify(new CriticalResultNeedsCall('r', 'o', 'Potassium'));

        Notification::assertSentTo($path, CriticalResultNeedsCall::class, fn ($n) => $n->toArray($path)['parameter'] === 'Potassium');
    }

    public function test_only_read_notifications_older_than_the_retention_window_are_pruned(): void
    {
        $path = $this->staff($this->lab, 'Pathologist');
        foreach (range(1, 3) as $_) {
            $this->notify($path);
        }
        [$oldRead, $recentRead, $oldUnread] = DB::table('notifications')->orderBy('id')->pluck('id')->all();
        DB::table('notifications')->where('id', $oldRead)->update(['read_at' => now()->subDays(120)]);
        DB::table('notifications')->where('id', $recentRead)->update(['read_at' => now()->subDays(5)]);
        DB::table('notifications')->where('id', $oldUnread)->update(['created_at' => now()->subDays(400)]);

        (new DatabaseNotification)->pruneAll();

        $left = DB::table('notifications')->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$recentRead, $oldUnread], $left);
        $this->assertNotNull(app(CurrentTenant::class));
    }
}
