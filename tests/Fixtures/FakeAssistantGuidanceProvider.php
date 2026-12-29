<?php

namespace Unified\SsoClient\Tests\Fixtures;

use Unified\SsoClient\Assistant\AssistantActor;
use Unified\SsoClient\Assistant\AssistantGuide;
use Unified\SsoClient\Contracts\AssistantGuidanceProvider;

class FakeAssistantGuidanceProvider implements AssistantGuidanceProvider
{
    public ?AssistantActor $lastActor = null;

    public int $textsBuilt = 0;

    public function instructions(AssistantActor $actor): string
    {
        $this->lastActor = $actor;

        return 'Crew Scheduling holds shifts and time off. Load the shift-swaps guide before changing a swap.';
    }

    public function guides(AssistantActor $actor): array
    {
        $this->lastActor = $actor;

        return [
            new AssistantGuide('shift-swaps', 'Shift swaps', 'Who approves a swap, and in what order.', function (): string {
                $this->textsBuilt++;

                return "# Shift swaps\n\nBoth people agree, then a supervisor approves.";
            }),
            new AssistantGuide('time-off', 'Time off', 'How requests and balances work.', '# Time off'),
        ];
    }
}
