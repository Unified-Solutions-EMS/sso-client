<?php

declare(strict_types=1);

namespace Unified\SsoClient\Security\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;
use Unified\SsoClient\Security\SecurityEventCoalescer;

/**
 * Sends the summary of one grouping window (SecurityEventCoalescer) once
 * the window has ended. Queued with a delay when the window's first repeat
 * is counted, so it needs no scheduler. If another process already sent
 * the summary, or the window has not ended yet, it does nothing.
 */
class FlushSecurityEventSummary implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(
        public string $fingerprint,
        public int $bucket,
    ) {}

    public function handle(SecurityEventCoalescer $coalescer): void
    {
        try {
            $summary = $coalescer->flush($this->fingerprint, $this->bucket);
        } catch (Throwable) {
            return;
        }

        if ($summary !== null) {
            (new SendSecurityEventToUnified($summary))->handle();
        }
    }
}
