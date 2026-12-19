<?php

namespace Unified\SsoClient\Tests\Fixtures\Training;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Unified\SsoClient\Contracts\SecurityMessage;

/** A sign-in code: always sent. */
class SignInCodeNotification extends Notification implements SecurityMessage
{
    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject('Your sign-in code')->line('123456');
    }
}
