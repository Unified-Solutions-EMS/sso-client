<?php

declare(strict_types=1);

namespace Unified\SsoClient\MasterData\CodeLists;

/**
 * One entry of a code list (CodeListMirror::items(), what a projection's
 * project() gets) as one reporting state sees it.
 */
final class CodeListItem
{
    /**
     * The entry with $stateFips' own levels (`levels`, `member_levels`,
     * `is_chartable`), or null when it is not reported in that state.
     *
     * An entry with no `states` has one set of levels: it comes back
     * unchanged in every state "Only report in" (`only_states`) allows.
     *
     * The levels are SSO's as sent. A state still using the home state's can
     * carry one its own list does not have, so an app that writes the
     * state's file drops those itself.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>|null
     */
    public static function inState(array $item, string $stateFips): ?array
    {
        if (! isset($item['states'])) {
            $onlyStates = $item['only_states'] ?? [];

            return $onlyStates === [] || in_array($stateFips, $onlyStates, true) ? $item : null;
        }

        foreach ($item['states'] as $state) {
            if ($state['state'] === $stateFips) {
                return array_replace($item, [
                    'levels' => $state['levels'],
                    'member_levels' => $state['member_levels'],
                    'is_chartable' => $state['is_chartable'],
                ]);
            }
        }

        return null;
    }
}
