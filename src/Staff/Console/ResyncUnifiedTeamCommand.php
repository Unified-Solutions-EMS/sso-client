<?php

declare(strict_types=1);

namespace Unified\SsoClient\Staff\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Unified\SsoClient\Staff\UnifiedTeam;
use Unified\SsoClient\Training\TrainingAccounts;

/**
 * Catches this app up on who is Unified staff and which agencies are
 * Unified's own (DEV-899).
 *
 * Both facts arrive day to day through sign-in and webhooks. Rows that
 * predate that (a staff account synced here before SSO sent staff roles on
 * the user block, an agency last touched before `is_internal` was mirrored)
 * are corrected by one run of this command per app.
 *
 * SSO's answer is the whole truth, so the run also clears a staff mark SSO
 * no longer holds. It fails closed: an unreachable or malformed answer
 * changes nothing. It never touches membership, roles or sign-in.
 */
class ResyncUnifiedTeamCommand extends Command
{
    protected $signature = 'sso:resync-unified-team
        {--dry-run : Report what would change without writing}';

    protected $description = 'Catch up users.staff_roles and companies.is_internal from SSO.';

    public function handle(): int
    {
        $answer = $this->fetch();

        if ($answer === null) {
            return self::FAILURE;
        }

        [$staffBySsoId, $internalSsoIds] = $answer;
        $dryRun = (bool) $this->option('dry-run');

        $users = $this->resyncUsers($staffBySsoId, $dryRun);
        $companies = $this->resyncCompanies($internalSsoIds, $dryRun);

        $verb = $dryRun ? 'would change' : 'changed';
        $this->info("Staff roles: {$users['marked']} marked, {$users['cleared']} cleared ({$verb}), {$users['unchanged']} already right.");
        $this->info("Internal agencies: {$companies['set']} set, {$companies['unset']} unset ({$verb}), {$companies['unchanged']} already right.");

        return self::SUCCESS;
    }

    /**
     * @return array{0: array<string, list<string>>, 1: list<string>}|null
     */
    private function fetch(): ?array
    {
        $baseUrl = rtrim((string) config('sso.base_url'), '/');
        $apiKey = (string) config('app.core_api_key');

        if ($baseUrl === '' || $apiKey === '') {
            $this->error('SSO base URL or the internal API key is not configured. Nothing changed.');

            return null;
        }

        try {
            $response = Http::withToken($apiKey)
                ->acceptJson()
                ->timeout((int) config('sso.timeout', 10))
                ->get($baseUrl.'/api/internal/unified-team');
        } catch (\Throwable) {
            $this->error('SSO could not be reached. Nothing changed.');

            return null;
        }

        $staff = $response->json('staff');
        $internal = $response->json('internal_company_ids');

        if (! $response->successful() || ! is_array($staff) || ! is_array($internal)) {
            $this->error("SSO answered {$response->status()} without the expected lists. Nothing changed.");

            return null;
        }

        $staffBySsoId = [];
        foreach ($staff as $row) {
            if (! is_array($row) || ! isset($row['id']) || ! is_array($row['staff_roles'] ?? null)) {
                $this->error('SSO sent a staff row this version does not understand. Nothing changed.');

                return null;
            }

            $staffBySsoId[(string) $row['id']] = array_values($row['staff_roles']);
        }

        return [$staffBySsoId, array_map('strval', array_values($internal))];
    }

    /**
     * @param  array<string, list<string>>  $staffBySsoId
     * @return array{marked: int, cleared: int, unchanged: int}
     */
    private function resyncUsers(array $staffBySsoId, bool $dryRun): array
    {
        $counts = ['marked' => 0, 'cleared' => 0, 'unchanged' => 0];
        $userModel = (string) config('sso.training.user_model', 'App\\Models\\User');

        if (! class_exists($userModel) || ! UnifiedTeam::tableHasColumn((new $userModel)->getTable(), UnifiedTeam::STAFF_ROLES_COLUMN)) {
            $this->warn('users.staff_roles is not there yet (run the package migrations). Staff roles skipped.');

            return $counts;
        }

        $userModel::query()
            ->whereNotNull('sso_id')
            ->where(function ($query) use ($staffBySsoId): void {
                $query->whereIn('sso_id', array_keys($staffBySsoId))
                    ->orWhereJsonLength(UnifiedTeam::STAFF_ROLES_COLUMN, '>', 0);
            })
            ->eachById(function ($user) use ($staffBySsoId, $dryRun, &$counts): void {
                $wanted = $staffBySsoId[(string) $user->sso_id] ?? [];

                if (! UnifiedTeam::staffRolesDiffer($user, $wanted)) {
                    $counts['unchanged']++;

                    return;
                }

                if (! $dryRun) {
                    UnifiedTeam::writeStaffRoles($user, $wanted);
                }

                $counts[$wanted === [] ? 'cleared' : 'marked']++;
            });

        return $counts;
    }

    /**
     * @param  list<string>  $internalSsoIds
     * @return array{set: int, unset: int, unchanged: int}
     */
    private function resyncCompanies(array $internalSsoIds, bool $dryRun): array
    {
        $counts = ['set' => 0, 'unset' => 0, 'unchanged' => 0];
        $companyModel = TrainingAccounts::companyModel();

        if (! class_exists($companyModel) || ! UnifiedTeam::tableHasColumn((new $companyModel)->getTable(), UnifiedTeam::INTERNAL_COLUMN)) {
            $this->warn('companies.is_internal is not there yet (run the package migrations). Internal agencies skipped.');

            return $counts;
        }

        $companyModel::query()
            ->whereNotNull('sso_company_id')
            ->eachById(function ($company) use ($internalSsoIds, $dryRun, &$counts): void {
                $wanted = in_array((string) $company->sso_company_id, $internalSsoIds, true);
                $updates = UnifiedTeam::companyUpdatesFor($company, [UnifiedTeam::INTERNAL_COLUMN => $wanted]);

                if ($updates === []) {
                    $counts['unchanged']++;

                    return;
                }

                if (! $dryRun) {
                    $company->forceFill($updates)->save();
                }

                $counts[$wanted ? 'set' : 'unset']++;
            });

        return $counts;
    }
}
