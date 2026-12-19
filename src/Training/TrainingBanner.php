<?php

declare(strict_types=1);

namespace Unified\SsoClient\Training;

use Illuminate\Database\Eloquent\Model;

/**
 * The words that mark a training account on screen (DEV-415), shared by the
 * optional `<x-unified-training-banner />` and anything else that shows it
 * (DEV-423's banner in every app, an Inertia shared prop). Null for every
 * company that is not a training account.
 */
class TrainingBanner
{
    /**
     * @param  Model|int|string|null  $company  the local company, its local id, or null for the session's
     */
    public static function text(Model|int|string|null $company = null): ?string
    {
        $agency = self::agencyName($company);

        return $agency === null ? null : self::sentence($agency);
    }

    public static function sentence(string $agency): string
    {
        return "Training account: {$agency}. Nothing here is a real call, patient or claim.";
    }

    /**
     * The main agency's name (the training account's own when this app has
     * no copy of the main agency), or null when this is not a training account.
     *
     * @param  Model|int|string|null  $company  the local company, its local id, or null for the session's
     */
    public static function agencyName(Model|int|string|null $company = null): ?string
    {
        try {
            $company ??= TrainingAccounts::sessionCompanyId();
            $mainSsoId = TrainingAccounts::mainSsoCompanyId($company);

            if ($mainSsoId === null) {
                return null;
            }

            $model = TrainingAccounts::companyModel();
            $name = $model::query()->where('sso_company_id', $mainSsoId)->value('name');

            if (! is_string($name) || trim($name) === '') {
                $name = $company instanceof Model
                    ? $company->getAttribute('name')
                    : $model::query()->whereKey($company)->value('name');
            }

            return is_string($name) && trim($name) !== '' ? trim($name) : 'your agency';
        } catch (\Throwable) {
            return null;
        }
    }
}
