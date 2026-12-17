<?php

namespace App\Notifications;

/** Stored notification `shift_reminder`: ids and short labels only, never patient data. */
class ShiftReminder extends LabNotification
{
    public function __construct(public string $shiftId, public string $openedAt) {}

    public static function event(): string
    {
        return 'shift_reminder';
    }

    public static function defaultChannels(): array
    {
        return ['in_app'];
    }

    public function payload(): array
    {
        return ['title' => 'Your cashier shift is still open'] + ['shift_id' => $this->shiftId, 'opened_at' => $this->openedAt];
    }
}
