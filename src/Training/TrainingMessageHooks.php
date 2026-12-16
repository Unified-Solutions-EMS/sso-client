<?php

declare(strict_types=1);

namespace Unified\SsoClient\Training;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Queue;

/**
 * Wires {@see TrainingMessages} into every app with no app code (DEV-415):
 * Laravel's notification and mail events (a `false` answer cancels the send),
 * and the queue, so a job dispatched while a training account is the current
 * company carries it and is pinned to it while it runs.
 */
class TrainingMessageHooks
{
    public static function register(Dispatcher $events): void
    {
        $events->listen(NotificationSending::class, static function (NotificationSending $event): ?bool {
            return app(TrainingMessages::class)->shouldStopNotification($event->notifiable, $event->notification, (string) $event->channel)
                ? false
                : null;
        });

        $events->listen(MessageSending::class, static function (MessageSending $event): ?bool {
            return app(TrainingMessages::class)->shouldStopMail($event) ? false : null;
        });

        Queue::createPayloadUsing(static function (): array {
            try {
                return app(TrainingMessages::class)->queuePayload();
            } catch (\Throwable) {
                return [];
            }
        });

        $events->listen(JobProcessing::class, static function (JobProcessing $event): void {
            $companyId = self::payloadCompany($event->job);

            if ($companyId !== null) {
                app(TrainingMessages::class)->pin(self::pinKey($event->job), $companyId);
            }
        });

        foreach ([JobProcessed::class, JobExceptionOccurred::class, JobFailed::class] as $done) {
            $events->listen($done, static function (object $event): void {
                if (isset($event->job) && $event->job instanceof Job) {
                    app(TrainingMessages::class)->unpin(self::pinKey($event->job));
                }
            });
        }
    }

    private static function payloadCompany(Job $job): int|string|null
    {
        try {
            $value = $job->payload()[TrainingMessages::PAYLOAD_KEY] ?? null;
        } catch (\Throwable) {
            return null;
        }

        return is_int($value) || (is_string($value) && $value !== '') ? $value : null;
    }

    private static function pinKey(Job $job): string
    {
        try {
            return 'job:'.($job->uuid() ?? $job->getJobId());
        } catch (\Throwable) {
            return 'job:'.spl_object_id($job);
        }
    }
}
