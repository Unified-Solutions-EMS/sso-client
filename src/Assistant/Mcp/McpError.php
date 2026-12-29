<?php

namespace Unified\SsoClient\Assistant\Mcp;

use RuntimeException;

/**
 * A JSON-RPC error answer. Messages never repeat what the caller sent:
 * arguments may carry PHI.
 */
class McpError extends RuntimeException
{
    public const PARSE = -32700;

    public const INVALID_REQUEST = -32600;

    public const METHOD_NOT_FOUND = -32601;

    public const INVALID_PARAMS = -32602;

    public const INTERNAL = -32603;

    public const HEADER_MISMATCH = -32020;

    public const UNSUPPORTED_VERSION = -32022;

    /** Ours; the standard leaves everything outside -32768..-32000 to the application. */
    public const REFUSED = 403;

    /**
     * @param  array<string, mixed>|null  $data
     */
    public function __construct(int $code, string $message, public readonly int $status = 200, public readonly ?array $data = null)
    {
        parent::__construct($message, $code);
    }
}
