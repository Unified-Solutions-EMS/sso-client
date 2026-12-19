<?php

declare(strict_types=1);

namespace Unified\SsoClient\Training;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Unified\SsoClient\Contracts\SecurityMessage;

/**
 * Training accounts never text, email or notify people (James, 2026-12-16);
 * sign-in, verification and two-step codes are the only exception
 * ({@see SecurityMessage}). This is the one check every send goes through.
 *
 * Which agency a message comes from, in order:
 *  1. a company pinned with {@see forCompany()} (a queued job dispatched from
 *     a training account carries its company and is pinned while it runs);
 *  2. the company selected in the current web session;
 *  3. with neither, the people it goes to: stopped only when every one of
 *     them belongs to training accounts and nothing else.
 * Anything still unknown is sent: wrongly stopping a live agency's message
 * is worse than one slipping out of a training account. Every error inside
 * the check sends the message too.
 */
class TrainingMessages
{
    /** Added to the payload of a job dispatched while a training account is the current company. */
    public const PAYLOAD_KEY = 'unified_training_company_id';

    private const MEMO_SECONDS = 30;

    /**
     * Always sent: sign-in and security messages. Laravel's own password
     * reset and email verification notifications (and subclasses) do not
     * carry {@see SecurityMessage}, so they are named here.
     */
    public const ALWAYS_SENT = [
        SecurityMessage::class,
        ResetPassword::class,
        VerifyEmail::class,
    ];

    /** @var array{0: bool, 1: int}|null whether any company here is a training account, and when it was asked */
    private ?array $anyTraining = null;

    /** @var array<string, int|string> pin key => local company id, newest last */
    private array $pins = [];

    private int $sequence = 0;

    /** @var array<string, array{0: bool, 1: int}> local company id => [training, checked at] */
    private array $memo = [];

    /**
     * Whether a message from this agency is stopped. The call apps make where
     * they send without Laravel's mail or notification system (a text through
     * SSO, Twilio, a push gateway). Null (agency unknown) is never stopped.
     *
     * @param  Model|int|string|null  $company  the local company, or its local id
     */
    public function stops(Model|int|string|null $company): bool
    {
        if ($company instanceof Model) {
            return $this->safely(fn (): bool => TrainingAccounts::isTraining($company));
        }

        return $this->isTrainingId($company);
    }

    public function stopsForSsoCompany(int|string|null $ssoCompanyId): bool
    {
        return $this->safely(fn (): bool => TrainingAccounts::isTrainingSsoCompany($ssoCompanyId));
    }

    /** Whether a message sent now, from the pinned or session company, is stopped. */
    public function stopsForCurrent(): bool
    {
        return $this->isTrainingId($this->currentCompanyId());
    }

    /**
     * Whether a person belongs only to training accounts here, so anything
     * sent to them comes from training. Someone in a live agency too is never
     * stopped by this rule.
     */
    public function stopsForUser(mixed $user): bool
    {
        if (! $user instanceof Model || $user->getKey() === null) {
            return false;
        }

        return $this->usersOnlyInTraining([$user->getKey()]);
    }

    /**
     * Run `$send` with this agency as the one messages come from, for a
     * queued job or scheduled command that knows its agency. Jobs dispatched
     * inside carry it on when it is a training account.
     *
     * @template T
     *
     * @param  Model|int|string|null  $company  the local company, or its local id
     * @param  callable(): T  $send
     * @return T
     */
    public function forCompany(Model|int|string|null $company, callable $send): mixed
    {
        $id = $company instanceof Model ? $company->getKey() : $company;

        if ($id === null || $id === '') {
            return $send();
        }

        $key = 'call:'.++$this->sequence;
        $this->pin($key, $id);

        try {
            return $send();
        } finally {
            $this->unpin($key);
        }
    }

    /** The local id of the agency messages come from right now, or null. */
    public function currentCompanyId(): int|string|null
    {
        if ($this->pins !== []) {
            return $this->pins[array_key_last($this->pins)];
        }

        return TrainingAccounts::sessionCompanyId();
    }

    public function pin(string $key, int|string $companyId): void
    {
        unset($this->pins[$key]);
        $this->pins[$key] = $companyId;
    }

    public function unpin(string $key): void
    {
        unset($this->pins[$key]);
    }

    /**
     * What a job dispatched now carries: the training company, or nothing
     * (a live agency's jobs are left exactly as they were).
     *
     * @return array<string, int|string>
     */
    public function queuePayload(): array
    {
        if (! $this->anyTrainingAccount()) {
            return [];
        }

        $id = $this->currentCompanyId();

        return $id !== null && $this->isTrainingId($id) ? [self::PAYLOAD_KEY => $id] : [];
    }

    /** For the NotificationSending listener. */
    public function shouldStopNotification(mixed $notifiable, object $notification, string $channel): bool
    {
        if (self::alwaysSent($notification::class) || in_array($channel, $this->inAppChannels(), true) || ! $this->anyTrainingAccount()) {
            return false;
        }

        return $this->stopsFor(
            fn (): bool => ! $notifiable instanceof AnonymousNotifiable && $this->stopsForUser($notifiable),
            ['channel' => $channel, 'message' => $notification::class],
        );
    }

    /** For the MessageSending listener: every email, Mailable or notification. */
    public function shouldStopMail(MessageSending $event): bool
    {
        foreach (['__laravel_mailable', '__laravel_notification'] as $key) {
            $class = $event->data[$key] ?? null;

            if (is_string($class) && self::alwaysSent($class)) {
                return false;
            }
        }

        if (! $this->anyTrainingAccount()) {
            return false;
        }

        $class = $event->data['__laravel_mailable'] ?? $event->data['__laravel_notification'] ?? 'mail';

        return $this->stopsFor(
            fn (): bool => $this->recipientsOnlyInTraining($event->message),
            ['channel' => 'mail', 'message' => is_string($class) ? $class : 'mail'],
        );
    }

    /**
     * @param  callable(): bool  $recipientsOnlyInTraining
     * @param  array<string, string>  $context
     */
    private function stopsFor(callable $recipientsOnlyInTraining, array $context): bool
    {
        $companyId = $this->safely(fn (): int|string|null => $this->currentCompanyId());

        if ($companyId !== null && $companyId !== false) {
            $stop = $this->isTrainingId($companyId);
            $reason = 'training_company';
        } else {
            $stop = $this->safely($recipientsOnlyInTraining);
            $reason = 'training_recipients';
        }

        if ($stop) {
            Log::info('Training account: message not sent', $context + [
                'reason' => $reason,
                'company_id' => $companyId === false ? null : $companyId,
            ]);
        }

        return $stop;
    }

    private function recipientsOnlyInTraining(mixed $message): bool
    {
        $companyModel = TrainingAccounts::companyModel();

        if (! $message instanceof Email || ! class_exists($companyModel) || ! TrainingAccounts::tableHasColumn((new $companyModel)->getTable())) {
            return false;
        }

        $emails = array_values(array_unique(array_map(
            fn (Address $address): string => strtolower($address->getAddress()),
            [...$message->getTo(), ...$message->getCc(), ...$message->getBcc()],
        )));

        if ($emails === []) {
            return false;
        }

        $userModel = (string) config('sso.training.user_model', 'App\\Models\\User');

        if (! class_exists($userModel)) {
            return false;
        }

        $users = $userModel::query()
            ->whereIn(DB::raw('lower(email)'), $emails)
            ->get(['id', 'email']);

        // An address that is not one of our people could be anyone: send.
        if ($users->map(fn (Model $user): string => strtolower((string) $user->getAttribute('email')))->unique()->count() < count($emails)) {
            return false;
        }

        return $this->usersOnlyInTraining($users->modelKeys());
    }

    /**
     * @param  list<int|string>  $userIds
     */
    private function usersOnlyInTraining(array $userIds): bool
    {
        return $this->safely(function () use ($userIds): bool {
            $model = TrainingAccounts::companyModel();

            if ($userIds === [] || ! class_exists($model)) {
                return false;
            }

            $companies = (new $model)->getTable();

            if (! TrainingAccounts::tableHasColumn($companies)) {
                return false;
            }

            $rows = DB::table('company_user')
                ->join($companies, "{$companies}.id", '=', 'company_user.company_id')
                ->whereIn('company_user.user_id', $userIds)
                ->get(['company_user.user_id', "{$companies}.".TrainingAccounts::COLUMN.' as training_for']);

            $byUser = [];

            foreach ($rows as $row) {
                $byUser[(string) $row->user_id][] = $row->training_for !== null && $row->training_for !== '';
            }

            foreach ($userIds as $userId) {
                $memberships = $byUser[(string) $userId] ?? [];

                if ($memberships === [] || in_array(false, $memberships, true)) {
                    return false;
                }
            }

            return true;
        });
    }

    private function isTrainingId(int|string|null $companyId): bool
    {
        if ($companyId === null || $companyId === '') {
            return false;
        }

        $now = time();
        $memo = $this->memo[(string) $companyId] ?? null;

        if ($memo !== null && $now - $memo[1] < self::MEMO_SECONDS) {
            return $memo[0];
        }

        $training = $this->safely(fn (): bool => TrainingAccounts::isTraining($companyId));
        $this->memo[(string) $companyId] = [$training, $now];

        return $training;
    }

    public static function alwaysSent(string $class): bool
    {
        foreach (self::ALWAYS_SENT as $always) {
            if (is_a($class, $always, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether this app holds any training account at all, asked at most once
     * every 30 seconds per process. Most apps have none, so a message there
     * never reaches the per-agency or per-recipient checks. Before the
     * column exists the answer is no without a query.
     */
    public function anyTrainingAccount(): bool
    {
        $now = time();

        if ($this->anyTraining !== null && $now - $this->anyTraining[1] < self::MEMO_SECONDS) {
            return $this->anyTraining[0];
        }

        $any = $this->safely(function (): bool {
            $model = TrainingAccounts::companyModel();

            if (! class_exists($model)) {
                return false;
            }

            $table = (new $model)->getTable();

            return TrainingAccounts::tableHasColumn($table)
                && DB::table($table)->whereNotNull(TrainingAccounts::COLUMN)->exists();
        });

        $this->anyTraining = [$any === true, $now];

        return $any === true;
    }

    /** @return list<string> */
    private function inAppChannels(): array
    {
        $channels = config('sso.training.in_app_channels', ['database', 'broadcast']);

        return is_array($channels) ? array_values(array_filter($channels, 'is_string')) : ['database', 'broadcast'];
    }

    public function flush(): void
    {
        $this->pins = [];
        $this->memo = [];
        $this->anyTraining = null;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $check
     * @return T|false
     */
    private function safely(callable $check): mixed
    {
        try {
            return $check();
        } catch (\Throwable $e) {
            Log::warning('Training account: could not tell where a message comes from, sending it', ['error' => $e->getMessage()]);

            return false;
        }
    }
}
