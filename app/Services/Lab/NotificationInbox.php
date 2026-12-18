<?php

namespace App\Services\Lab;

use App\Models\Platform\DatabaseNotification;
use App\Models\Platform\NotificationPreference;
use App\Models\User;
use App\Notifications\ApprovalDecided;
use App\Notifications\ApprovalRequested;
use App\Notifications\CriticalResultNeedsCall;
use App\Notifications\InvoiceDue;
use App\Notifications\ResultReadyAtProcessingBranch;
use App\Notifications\ResultReadyToApprove;
use App\Notifications\ResultReadyToVerify;
use App\Notifications\SampleRejected;
use App\Notifications\SampleTransferRefused;
use App\Notifications\SampleTransferSent;
use App\Notifications\ShiftReminder;
use App\Notifications\StockAlert;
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
    ];

    public const CHANNELS = ['in_app', 'email'];

    /** @return array{unread: int, latest_at: ?string} cheap enough to poll every 20-30 s */
    public function unread(User $user): array
    {
        $row = DatabaseNotification::query()->where('notifiable_id', $user->getKey())->whereNull('read_at')->selectRaw('COUNT(*) AS n, MAX(created_at) AS latest')->first();

        return ['unread' => (int) $row->n, 'latest_at' => $row->latest === null ? null : Carbon::parse($row->latest)->toIso8601String()];
    }

    public function markRead(User $user, array $ids): int
    {
        return DatabaseNotification::query()->where('notifiable_id', $user->getKey())->whereIn('id', $ids)->whereNull('read_at')->update(['read_at' => now()]);
    }

    public function markAllRead(User $user): int
    {
        return DatabaseNotification::query()->where('notifiable_id', $user->getKey())->whereNull('read_at')->update(['read_at' => now()]);
    }

    /** @return array<string, array<string, bool>> event => channel => enabled (defaults merged with stored choices) */
    public function preferences(User $user): array
    {
        $out = [];
        foreach (self::EVENTS as $event => $class) {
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
        DB::transaction(function () use ($user, $prefs) {
            foreach ($prefs as $event => $channels) {
                if (! isset(self::EVENTS[$event])) {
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
