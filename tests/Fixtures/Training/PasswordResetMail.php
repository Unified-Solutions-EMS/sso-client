<?php

namespace Unified\SsoClient\Tests\Fixtures\Training;

use Illuminate\Mail\Mailable;
use Unified\SsoClient\Contracts\SecurityMessage;

/** A security email: always sent. */
class PasswordResetMail extends Mailable implements SecurityMessage
{
    public function build(): static
    {
        return $this->subject('Reset your password')->html('<p>Reset</p>');
    }
}
