<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

class CriticalResultNeedsCall extends LabNotification
{
    public function __construct(public string $resultId, public string $orderId, public string $parameterName) {}

    public static function event(): string
    {
        return 'critical_result';
    }

    public static function defaultChannels(): array
    {
        return ['in_app', 'email'];
    }

    public function payload(): array
    {
        return ['title' => 'Critical value needs a phone call', 'result_id' => $this->resultId, 'order_id' => $this->orderId, 'parameter' => $this->parameterName];
    }

    /** No patient data in e-mail: the recipient opens the app to see which result it is. */
    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject('Critical value needs a phone call')->line('A critical result is waiting for a documented call. Open the lab system to see it.');
    }
}
