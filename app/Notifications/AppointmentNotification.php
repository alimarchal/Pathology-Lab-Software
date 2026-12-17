<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** On-demand e-mail of an appointment confirmation / reminder. Carries the text only; nothing else about the patient. */
class AppointmentNotification extends Notification
{
    public function __construct(public string $subject, public string $body) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject($this->subject)->line($this->body);
    }
}
