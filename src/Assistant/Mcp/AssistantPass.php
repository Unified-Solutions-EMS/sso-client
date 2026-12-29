<?php

namespace Unified\SsoClient\Assistant\Mcp;

use Illuminate\Support\Str;
use JsonException;
use RuntimeException;

/**
 * The short-lived pass SSO sends with every agent server request: which app,
 * which person at which agency (or which website visitor), whether staff are
 * acting for them, and whether the call is an Undo being replayed. SSO issues
 * one per request; the app it names is the only one that accepts it.
 *
 *   AssistantPass::forMember('crew-scheduling', $ssoUserId, $ssoCompanyId, $impersonating)->issue()
 *
 * Signed with a key derived from CORE_APP_API_KEY, so there is no secret of
 * its own to set or rotate; during a rotation a pass signed with the previous
 * key is still read, as ValidateCoreApiKey still accepts that key.
 */
final readonly class AssistantPass
{
    public const HEADER = 'X-Unified-Assistant-Pass';

    /** How long after issue the receiving app accepts it. */
    public const LIFETIME_SECONDS = 120;

    /** How far apart the two servers' clocks may be. */
    private const CLOCK_SKEW_SECONDS = 30;

    private const KEY_CONTEXT = 'unified-assistant-pass-v1';

    private function __construct(
        public string $appSlug,
        public ?int $ssoUserId,
        public ?int $ssoCompanyId,
        public bool $impersonating,
        public bool $undoReplay,
        public ?string $visitorId,
    ) {}

    public static function forMember(string $appSlug, int $ssoUserId, int $ssoCompanyId, bool $impersonating = false, bool $undoReplay = false): self
    {
        return new self($appSlug, $ssoUserId, $ssoCompanyId, $impersonating, $undoReplay, null);
    }

    public static function forVisitor(string $appSlug, string $visitorId): self
    {
        return new self($appSlug, null, null, false, false, strtolower($visitorId));
    }

    public function issue(): string
    {
        $key = (string) config('app.core_api_key', '');

        if ($key === '') {
            throw new RuntimeException('An Assistant pass needs app.core_api_key.');
        }

        $claims = self::encode(json_encode([
            'app' => $this->appSlug,
            'sso_user_id' => $this->ssoUserId,
            'sso_company_id' => $this->ssoCompanyId,
            'impersonating' => $this->impersonating,
            'undo_replay' => $this->undoReplay,
            'visitor_id' => $this->visitorId,
            'issued_at' => now()->getTimestamp(),
        ], JSON_THROW_ON_ERROR));

        return $claims.'.'.self::encode(self::sign($claims, $key));
    }

    /**
     * @throws AssistantPassRefused
     */
    public static function read(?string $pass): self
    {
        if ($pass === null || $pass === '') {
            throw new AssistantPassRefused('missing');
        }

        $parts = explode('.', $pass);

        if (count($parts) !== 2) {
            throw new AssistantPassRefused('malformed');
        }

        if (! self::signedByUs($parts[0], self::decode($parts[1]))) {
            throw new AssistantPassRefused('bad_signature');
        }

        try {
            $claims = json_decode(self::decode($parts[0]), true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new AssistantPassRefused('malformed');
        }

        $claims = is_array($claims) ? $claims : [];
        $appSlug = (string) config('sso.app_slug', '');

        if ($appSlug === '' || ($claims['app'] ?? null) !== $appSlug) {
            throw new AssistantPassRefused('other_app');
        }

        $issuedAt = $claims['issued_at'] ?? null;
        $now = now()->getTimestamp();

        if (! is_int($issuedAt) || $issuedAt > $now + self::CLOCK_SKEW_SECONDS || $now > $issuedAt + self::LIFETIME_SECONDS + self::CLOCK_SKEW_SECONDS) {
            throw new AssistantPassRefused('expired');
        }

        $visitorId = $claims['visitor_id'] ?? null;

        if (is_string($visitorId) && Str::isUuid($visitorId)) {
            return self::forVisitor($appSlug, $visitorId);
        }

        $ssoUserId = $claims['sso_user_id'] ?? null;
        $ssoCompanyId = $claims['sso_company_id'] ?? null;

        if (! is_int($ssoUserId) || ! is_int($ssoCompanyId)) {
            throw new AssistantPassRefused('malformed');
        }

        return self::forMember(
            $appSlug,
            $ssoUserId,
            $ssoCompanyId,
            ($claims['impersonating'] ?? false) === true,
            ($claims['undo_replay'] ?? false) === true,
        );
    }

    private static function signedByUs(string $claims, string $signature): bool
    {
        foreach ([config('app.core_api_key'), config('sso.core_api_key_previous')] as $key) {
            if (is_string($key) && $key !== '' && hash_equals(self::sign($claims, $key), $signature)) {
                return true;
            }
        }

        return false;
    }

    private static function sign(string $claims, string $key): string
    {
        return hash_hmac('sha256', $claims, hash_hmac('sha256', self::KEY_CONTEXT, $key, true), true);
    }

    private static function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    /** '' for anything that is not base64url, which no signature or claims match. */
    private static function decode(string $value): string
    {
        return (string) base64_decode(strtr($value, '-_', '+/'), true);
    }
}
