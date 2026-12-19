<?php

declare(strict_types=1);

namespace Unified\SsoClient\Training\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Unified\SsoClient\Training\Clone\CloneRunner;
use Unified\SsoClient\Training\TrainingAccounts;
use Unified\SsoClient\Training\TrainingCloners;
use Unified\SsoClient\Training\TrainingCloneStatusReporter;
use Unified\SsoClient\Training\TrainingMessages;
use Unified\SsoClient\Trial\Exceptions\TrialMasterDataNotReadyException;
use Unified\SsoClient\Trial\TrialMasterDataSync;

/**
 * Copies the main agency's setup into its training account by the app's
 * allow list, after `training.clone` was confirmed with SSO (DEV-415). One
 * clone per training account at a time (shared-cache lock); a second run
 * adds only what is new. When SSO copied its own lists first (`master_data`
 * on the event), this app's mirrors for the training account are resynced
 * before anything that points at them is copied.
 */
class CloneTrainingAccount implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public int $timeout = 600;

    /** @var list<int> */
    public array $backoff = [10, 60, 120, 480];

    /**
     * @param  array<string, array<string, string>>  $ssoIdMap
     * @param  array<string, mixed>|null  $masterData
     */
    public function __construct(
        public int|string $trainingCompanyId,
        public int|string $mainCompanyId,
        public string $trainingSsoCompanyId,
        public string $mainSsoCompanyId,
        public ?string $cloneId = null,
        public array $ssoIdMap = [],
        public ?array $masterData = null,
    ) {}

    public function handle(CloneRunner $runner, TrainingCloneStatusReporter $reporter): void
    {
        $cloner = TrainingCloners::resolve();

        if ($cloner === null) {
            return;
        }

        // The link was confirmed with SSO and stored when the event arrived;
        // if it changed since (unlinked, linked elsewhere), copy nothing.
        if (TrainingAccounts::mainSsoCompanyId($this->trainingCompanyId) !== $this->mainSsoCompanyId
            || TrainingAccounts::isTraining($this->mainCompanyId)) {
            Log::warning('Training clone: the training link changed before the copy ran, nothing copied', [
                'company_id' => $this->trainingCompanyId,
                'main_company_id' => $this->mainCompanyId,
            ]);
            $reporter->report($this->trainingSsoCompanyId, $this->cloneId, TrainingCloneStatusReporter::FAILED, reason: 'link_changed');

            return;
        }

        $lock = Cache::lock('sso-training-clone:'.$this->trainingCompanyId, $this->timeout);

        if (! $lock->get()) {
            $this->release(30);

            return;
        }

        try {
            if (is_array($this->masterData) && app(TrialMasterDataSync::class)->mirrors() !== []) {
                app(TrialMasterDataSync::class)->sync((int) $this->trainingCompanyId, $this->trainingSsoCompanyId, $this->masterData);
            }

            $counts = app(TrainingMessages::class)->forCompany(
                $this->trainingCompanyId,
                fn (): array => $runner->run($cloner->plan(), $this->mainCompanyId, $this->trainingCompanyId, $this->ssoIdMap),
            );
        } catch (TrialMasterDataNotReadyException $e) {
            Log::info('Training clone: shared lists not mirrored yet, trying again', ['company_id' => $this->trainingCompanyId, 'reason' => $e->getMessage()]);

            throw $e;
        } finally {
            $lock->release();
        }

        $reporter->report($this->trainingSsoCompanyId, $this->cloneId, TrainingCloneStatusReporter::CLONED, $counts);
    }

    public function failed(?\Throwable $e): void
    {
        Log::error('Training clone failed', [
            'company_id' => $this->trainingCompanyId,
            'main_company_id' => $this->mainCompanyId,
            'error' => $e?->getMessage(),
        ]);

        app(TrainingCloneStatusReporter::class)->report($this->trainingSsoCompanyId, $this->cloneId, TrainingCloneStatusReporter::FAILED, reason: 'error');
    }
}
