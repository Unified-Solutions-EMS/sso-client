<?php

namespace Unified\SsoClient\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Unified\SsoClient\Texts\SyncedUserColumns;
use Unified\SsoClient\Texts\TextKind;

/**
 * The person's own choices about which texts they get, kept in
 * `users.text_preferences` (package migration) and synced from SSO at sign-in
 * and on `user.created` / `user.updated`. Every text an app sends a person
 * goes through `wantsText()` (one person) or `wantsText` the scope (a list);
 * sign-in and verification codes are the only texts that skip it.
 *
 * @mixin Model
 */
trait ReceivesTexts
{
    public function initializeReceivesTexts(): void
    {
        $this->mergeCasts([SyncedUserColumns::TEXT_PREFERENCES => 'array']);
    }

    public function wantsText(TextKind $kind): bool
    {
        return $this->textPreferences()[$kind->value];
    }

    /**
     * What the person gets for every kind: their choice, or the default.
     *
     * @return array<string, bool>
     */
    public function textPreferences(): array
    {
        $stored = $this->getAttribute(SyncedUserColumns::TEXT_PREFERENCES);

        return TextKind::effective(is_array($stored) || is_string($stored) ? $stored : null);
    }

    /**
     * Only the people who get this kind of text. A missing choice counts as
     * the kind's default. Before the column exists every person is treated
     * as having the defaults, so a kind that starts off reaches nobody.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeWantsText(Builder $query, TextKind $kind): Builder
    {
        if (! SyncedUserColumns::has($this, SyncedUserColumns::TEXT_PREFERENCES)) {
            return $kind->defaultEnabled() ? $query : $query->whereRaw('1 = 0');
        }

        $path = $query->qualifyColumn(SyncedUserColumns::TEXT_PREFERENCES).'->'.$kind->value;

        if (! $kind->defaultEnabled()) {
            return $query->where($path, true);
        }

        return $query->where(static function (Builder $query) use ($path): void {
            $query->whereNull($path)->orWhere($path, true);
        });
    }
}
