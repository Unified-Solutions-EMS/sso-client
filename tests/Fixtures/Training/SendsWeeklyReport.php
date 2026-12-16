<?php

namespace Unified\SsoClient\Tests\Fixtures\Training;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Mail;

/** A queued job that emails, like a scheduled report. */
class SendsWeeklyReport implements ShouldQueue
{
    use Dispatchable, Queueable;

    public function __construct(public string $to) {}

    public function handle(): void
    {
        Mail::to($this->to)->send(new WeeklyReportMail);
    }
}
