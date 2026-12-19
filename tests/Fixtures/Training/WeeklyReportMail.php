<?php

namespace Unified\SsoClient\Tests\Fixtures\Training;

use Illuminate\Mail\Mailable;

/** An ordinary app email. */
class WeeklyReportMail extends Mailable
{
    public function build(): static
    {
        return $this->subject('Weekly report')->html('<p>Report</p>');
    }
}
