<?php

declare(strict_types=1);

namespace Unified\SsoClient\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Unified\SsoClient\Training\TrainingAccounts;

/**
 * For the app's Company model: whether this agency is a training account
 * (DEV-415). The link comes from SSO (`companies.training_for_sso_company_id`,
 * package migration); before the column exists every company reads as live.
 *
 * @mixin Model
 */
trait KnowsTrainingAccount
{
    public function isTraining(): bool
    {
        return TrainingAccounts::isTraining($this);
    }

    /** The SSO id of the main agency this training account is for, or null. */
    public function trainingForSsoCompanyId(): ?string
    {
        return TrainingAccounts::mainSsoCompanyId($this);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeTraining(Builder $query): Builder
    {
        if (! TrainingAccounts::tableHasColumn($this->getTable())) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereNotNull($query->qualifyColumn(TrainingAccounts::COLUMN));
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeNotTraining(Builder $query): Builder
    {
        if (! TrainingAccounts::tableHasColumn($this->getTable())) {
            return $query;
        }

        return $query->whereNull($query->qualifyColumn(TrainingAccounts::COLUMN));
    }
}
