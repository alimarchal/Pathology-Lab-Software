<?php

namespace App\Notifications;

use App\Models\Platform\NotificationPreference;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Base class of every stored notification. Channels follow the user's preferences (notification_preferences) with the event's
 * defaults; the payload must carry ids and short labels only, never PHI (it is shown in toasts and may be mirrored to a websocket).
 */
abstract class LabNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** Stable key used by notification_preferences. */
    abstract public static function event(): string;

    /** @return list<string> preference channels used when the user chose nothing */
    public static function defaultChannels(): array
    {
        return ['in_app'];
    }

    /** @return array<string, mixed> */
    abstract public function payload(): array;

    public function via(object $notifiable): array
    {
        $channels = NotificationPreference::channelsFor($notifiable, static::event(), static::defaultChannels());

        return collect($channels)->map(fn ($c) => NotificationPreference::CHANNEL_MAP[$c] ?? null)->filter()->values()->all();
    }

    /** Generic, PHI-free mail: ids and the event label only; the full detail is behind the login. */
    public function toMail(object $notifiable): MailMessage
    {
        $label = ucfirst(str_replace('_', ' ', static::event()));

        return (new MailMessage)->subject($label)->line($label.': there is something waiting for you in the lab system.')->action('Open', url('/lab/notifications'));
    }

    public function toArray(object $notifiable): array
    {
        return ['event' => static::event()] + $this->payload();
    }
}
