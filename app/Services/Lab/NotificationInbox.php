<?php

namespace App\Services\Lab;

use App\Models\Platform\DatabaseNotification;
use App\Models\Platform\NotificationPreference;
use App\Models\User;
use App\Notifications\ApprovalDecided;
use App\Notifications\ApprovalRequested;
use App\Notifications\BackupFailed;
use App\Notifications\CriticalResultNeedsCall;
use App\Notifications\InvoiceDue;
use App\Notifications\PeriodRequestDecided;
use App\Notifications\PeriodRequested;
use App\Notifications\ResultReadyAtProcessingBranch;
use App\Notifications\ResultReadyToApprove;
use App\Notifications\ResultReadyToVerify;
use App\Notifications\SampleRejected;
use App\Notifications\SampleTransferRefused;
use App\Notifications\SampleTransferSent;
use App\Notifications\ShiftReminder;
use App\Notifications\StockAlert;
use App\Services\Access\EffectivePermissions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** The bell: unread count for polling, mark read, and per-event channel preferences. */
class NotificationInbox
{
    /** event key => notification class (the catalogue shown in the preferences screen). */
    public const EVENTS = [
        'critical_result' => CriticalResultNeedsCall::class, 'result_ready_to_verify' => ResultReadyToVerify::class, 'result_ready_to_approve' => ResultReadyToApprove::class,
        'sample_rejected' => SampleRejected::class, 'stock_alert' => StockAlert::class, 'invoice_due' => InvoiceDue::class, 'shift_reminder' => ShiftReminder::class,
        'approval_requested' => ApprovalRequested::class, 'approval_decided' => ApprovalDecided::class,
        'sample_transfer_sent' => SampleTransferSent::class, 'sample_transfer_refused' => SampleTransferRefused::class, 'result_ready_processing' => ResultReadyAtProcessingBranch::class,
        'backup_failed' => BackupFailed::class, 'period_requested' => PeriodRequested::class, 'period_request_decided' => PeriodRequestDecided::class,
    ];

    /** event key => permission(s) (`a|b` = any of) a person must effectively hold to receive and see it; a switched-off feature or a per-user deny removes the event. */
    public const EVENT_PERMISSION = [
        'critical_result' => 'results.notify_critical', 'result_ready_to_verify' => 'results.verify|imaging.verify', 'result_ready_to_approve' => 'results.approve|imaging.approve',
        'sample_rejected' => 'samples.view', 'stock_alert' => 'stock.view', 'invoice_due' => 'invoices.view', 'shift_reminder' => 'shifts.open',
        'approval_requested' => 'discounts.approve|waivers.approve', 'approval_decided' => 'discounts.apply|waivers.request',
        'sample_transfer_sent' => 'samples.transfer|samples.receive_transfer', 'sample_transfer_refused' => 'samples.transfer|samples.receive_transfer', 'result_ready_processing' => 'samples.transfer|samples.receive_transfer',
        'backup_failed' => 'backups.manage', 'period_requested' => 'accounting.periods_manage', 'period_request_decided' => 'accounting.view',
    ];

    public const CHANNELS = ['in_app', 'email'];

    /** @return list<string> event keys this user may receive (effective permissions: roles + grants - denies - modules - switched-off features) */
    public function eventsFor(User $user): array
    {
        $has = array_flip(app(EffectivePermissions::class)->names($user));

        return array_values(array_filter(array_keys(self::EVENTS), function (string $event) use ($has): bool {
            foreach (explode('|', self::EVENT_PERMISSION[$event] ?? '') as $p) {
                if ($p !== '' && isset($has[$p])) {
                    return true;
                }
            }

            return false;
        }));
    }

    /** Stored notifications of this user, minus events of features the user may no longer use (and any unknown event is kept). @return Builder<DatabaseNotification> */
    public function visible(User $user): Builder
    {
        $blocked = array_values(array_diff(array_keys(self::EVENTS), $this->eventsFor($user)));

        return DatabaseNotification::query()->where('notifiable_id', $user->getKey())
            ->when($blocked !== [], fn ($q) => $q->whereRaw("COALESCE(data ->> 'event', '') NOT IN (".implode(',', array_fill(0, count($blocked), '?')).')', $blocked));
    }

    /** @return array{unread: int, latest_at: ?string} cheap enough to poll every 20-30 s */
    public function unread(User $user): array
    {
        $row = $this->visible($user)->whereNull('read_at')->selectRaw('COUNT(*) AS n, MAX(created_at) AS latest')->first();

        return ['unread' => (int) $row->n, 'latest_at' => $row->latest === null ? null : Carbon::parse($row->latest)->toIso8601String()];
    }

    public function markRead(User $user, array $ids): int
    {
        return $this->visible($user)->whereIn('id', $ids)->whereNull('read_at')->update(['read_at' => now()]);
    }

    public function markAllRead(User $user): int
    {
        return $this->visible($user)->whereNull('read_at')->update(['read_at' => now()]);
    }

    /** @return array<string, array<string, bool>> event => channel => enabled (defaults merged with stored choices) */
    public function preferences(User $user): array
    {
        $out = [];
        $mine = $this->eventsFor($user);
        foreach (self::EVENTS as $event => $class) {
            if (! in_array($event, $mine, true)) {
                continue;   // an event of a feature this person cannot use is not offered
            }
            $effective = NotificationPreference::channelsFor($user, $event, $class::defaultChannels());
            foreach (self::CHANNELS as $c) {
                $out[$event][$c] = in_array($c, $effective, true);
            }
        }

        return $out;
    }

    /** @param array<string, array<string, bool>> $prefs */
    public function savePreferences(User $user, array $prefs): void
    {
        $allowed = $this->eventsFor($user);
        DB::transaction(function () use ($user, $prefs, $allowed) {
            foreach ($prefs as $event => $channels) {
                if (! isset(self::EVENTS[$event]) || ! in_array($event, $allowed, true)) {
                    continue;
                }
                foreach ($channels as $channel => $enabled) {
                    if (! in_array($channel, self::CHANNELS, true)) {
                        continue;
                    }
                    NotificationPreference::query()->updateOrCreate(['user_id' => $user->getKey(), 'event' => $event, 'channel' => $channel], ['enabled' => (bool) $enabled]);
                }
            }
        });
    }
}
