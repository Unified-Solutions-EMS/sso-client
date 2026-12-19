<?php

namespace Unified\SsoClient\Tests\Fixtures\Training;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** An ordinary app notification: an email and a row for the bell. */
class ShiftChangedNotification extends Notification
{
    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject('Your shift changed')->line('Your shift changed.');
    }

    /** @return array<string, string> */
    public function toArray(object $notifiable): array
    {
        return ['message' => 'Your shift changed.'];
    }
}
