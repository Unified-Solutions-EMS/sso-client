<?php

namespace Unified\SsoClient\Assistant\Mcp;

use RuntimeException;

/** `$reason` is for the security event; the caller is only told it was refused. */
class AssistantPassRefused extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('Assistant pass refused: '.$reason);
    }
}
