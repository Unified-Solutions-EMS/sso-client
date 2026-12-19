<?php

declare(strict_types=1);

namespace Unified\SsoClient\Training;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * What a person sees about training accounts in this app (DEV-423): the
 * banner in a training account, Switch to Live there for people who also
 * belong to the main agency, and Switch to Training in a main agency for
 * people who also belong to one of its training accounts.
 *
 * Read only from this app's synced tables: `companies.training_for_sso_company_id`
 * (the link) and `company_user` (who belongs where, as `/api/user` and the
 * user webhooks keep it). Every link goes to SSO's switch address,
 * `{SSO}/switch-account?to={ssoCompanyId}&app={this app's slug}`; SSO
 * checks the move again and refuses anything it would not allow, so a stale
 * local copy can at worst show a link that SSO turns down.
 *
 * Fail quiet: any error answers "nothing to show", so a live agency never
 * sees a training banner or link because something went wrong.
 */
final class TrainingSwitch
{
    public const LIVE_LABEL = 'Switch to Live';

    public const TRAINING_LABEL = 'Switch to Training';

    /** Apps that never show the banner or the links: SSO draws its own, the staff-only apps have no agency users. */
    public const DEFAULT_APPS_WITHOUT = ['sso', 'crm', 'devops'];

    /**
     * @param  array{sso_company_id: string, name: string, label: string, url: string}|null  $live
     * @param  list<array{sso_company_id: string, name: string, label: string, url: string}>  $training
     */
    private function __construct(
        public readonly ?string $agency,
        public readonly ?array $live,
        public readonly array $training,
    ) {}

    public static function none(): self
    {
        return new self(null, null, []);
    }

    /** For the person signed in and the company selected in this web session. */
    public static function current(): self
    {
        try {
            $user = Auth::user();
        } catch (\Throwable) {
            return self::none();
        }

        return self::for($user, TrainingAccounts::sessionCompanyId());
    }

    /**
     * Without a person there are no links, only the banner.
     *
     * @param  Model|int|string|null  $company  the local company, or its local id
     */
    public static function for(?Authenticatable $user, Model|int|string|null $company): self
    {
        if ($company === null || $company === '' || ! self::shownInThisApp()) {
            return self::none();
        }

        try {
            if (! app(TrainingMessages::class)->anyTrainingAccount()) {
                return self::none();
            }

            return self::resolve($user?->getAuthIdentifier(), $company instanceof Model ? $company->getKey() : $company);
        } catch (\Throwable) {
            return self::none();
        }
    }

    /** Whether this app shows training banners and links at all (never in SSO or the staff-only apps). */
    public static function shownInThisApp(): bool
    {
        $without = config('sso.training.apps_without_banner', self::DEFAULT_APPS_WITHOUT);

        return ! in_array((string) config('sso.app_slug'), is_array($without) ? $without : self::DEFAULT_APPS_WITHOUT, true);
    }

    /** SSO's switch address for an agency, landing back in this app. */
    public static function url(int|string $ssoCompanyId): string
    {
        return rtrim((string) config('sso.base_url'), '/').'/switch-account?'.http_build_query([
            'to' => (string) $ssoCompanyId,
            'app' => (string) config('sso.app_slug'),
        ]);
    }

    public function isTraining(): bool
    {
        return $this->agency !== null;
    }

    /** "Training account: {agency}. Nothing here is a real call, patient or claim.", or null in a live account. */
    public function bannerText(): ?string
    {
        return $this->agency === null ? null : TrainingBanner::sentence($this->agency);
    }

    /**
     * The user-menu links, in order: Switch to Live, or one Switch to
     * Training per training account the person also belongs to.
     *
     * @return list<array{sso_company_id: string, name: string, label: string, url: string}>
     */
    public function links(): array
    {
        return $this->live !== null ? [$this->live] : $this->training;
    }

    /**
     * The shape for an Inertia shared prop (`'training' => fn () => TrainingSwitch::current()->toArray()`).
     *
     * @return array{is_training: bool, banner: ?string, live: array{name: string, url: string}|null, links: list<array{label: string, url: string}>}
     */
    public function toArray(): array
    {
        return [
            'is_training' => $this->isTraining(),
            'banner' => $this->bannerText(),
            'live' => $this->live === null ? null : ['name' => $this->live['name'], 'url' => $this->live['url']],
            'links' => array_map(static fn (array $link): array => ['label' => $link['label'], 'url' => $link['url']], $this->links()),
        ];
    }

    private static function resolve(int|string|null $userId, int|string $companyId): self
    {
        $model = TrainingAccounts::companyModel();

        if (! class_exists($model)) {
            return self::none();
        }

        $instance = new $model;
        $table = $instance->getTable();

        if (! TrainingAccounts::tableHasColumn($table)) {
            return self::none();
        }

        /** @var Connection $db */
        $db = $instance->getConnection();
        $key = $instance->getKeyName();

        $current = $db->table($table)->where($key, $companyId)->first([$key, 'name', 'sso_company_id', TrainingAccounts::COLUMN]);

        if ($current === null) {
            return self::none();
        }

        $mainSsoId = self::id($current->{TrainingAccounts::COLUMN} ?? null);

        if ($mainSsoId !== null) {
            $main = $db->table($table)->where('sso_company_id', $mainSsoId)->first([$key, 'name']);
            $agency = self::name($main->name ?? null) ?? self::name($current->name ?? null) ?? 'your agency';
            $live = null;

            if ($main !== null && $userId !== null && self::isMember($db, $userId, $main->{$key})) {
                $live = self::link($mainSsoId, $agency, self::LIVE_LABEL);
            }

            return new self($agency, $live, []);
        }

        $ssoId = self::id($current->sso_company_id ?? null);

        if ($ssoId === null || $userId === null) {
            return self::none();
        }

        $rows = $db->table($table)
            ->join('company_user', 'company_user.company_id', '=', $table.'.'.$key)
            ->where('company_user.user_id', $userId)
            ->where($table.'.'.TrainingAccounts::COLUMN, $ssoId)
            ->whereNotNull($table.'.sso_company_id')
            ->distinct()
            ->get([$table.'.sso_company_id', $table.'.name']);

        $accounts = [];

        foreach ($rows as $row) {
            $id = self::id($row->sso_company_id ?? null);

            if ($id !== null) {
                $accounts[] = ['sso_company_id' => $id, 'name' => self::name($row->name ?? null) ?? 'Training'];
            }
        }

        usort($accounts, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));

        $training = array_map(
            static fn (array $account): array => self::link(
                $account['sso_company_id'],
                $account['name'],
                count($accounts) === 1 ? self::TRAINING_LABEL : "Switch to {$account['name']}",
            ),
            $accounts,
        );

        return new self(null, null, $training);
    }

    private static function isMember(Connection $db, int|string $userId, mixed $companyId): bool
    {
        return $db->table('company_user')->where('user_id', $userId)->where('company_id', $companyId)->exists();
    }

    /**
     * @return array{sso_company_id: string, name: string, label: string, url: string}
     */
    private static function link(string $ssoCompanyId, string $name, string $label): array
    {
        return ['sso_company_id' => $ssoCompanyId, 'name' => $name, 'label' => $label, 'url' => self::url($ssoCompanyId)];
    }

    private static function id(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : (string) $value;
    }

    private static function name(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
