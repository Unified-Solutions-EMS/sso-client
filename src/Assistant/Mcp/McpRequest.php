<?php

namespace Unified\SsoClient\Assistant\Mcp;

use Illuminate\Http\Request;
use stdClass;

/**
 * One JSON-RPC message, checked against the MCP transport rules. Read from
 * the raw body, because an app's ConvertEmptyStringsToNull / TrimStrings
 * middleware rewrites the parsed input.
 *
 * Two generations of the standard are served, both without any session:
 * 2026-07-28 ("modern": version and capabilities on every request, mirrored
 * in headers) and the earlier versions that open with `initialize`.
 */
final readonly class McpRequest
{
    public const MODERN_VERSION = '2026-07-28';

    /** Newest first. 2025-03-26 is left out: it requires batches. */
    public const HANDSHAKE_VERSIONS = ['2025-11-25', '2025-06-18'];

    private const META = 'io.modelcontextprotocol/';

    /** The body field each method mirrors in the Mcp-Name header. */
    private const NAMED = ['tools/call' => 'name', 'resources/read' => 'uri'];

    /**
     * @param  array<array-key, mixed>  $params
     */
    private function __construct(
        public string|int|null $id,
        public string $method,
        public array $params,
        public bool $modern,
    ) {}

    /**
     * @return list<string>
     */
    public static function versions(): array
    {
        return [self::MODERN_VERSION, ...self::HANDSHAKE_VERSIONS];
    }

    /**
     * The message's id when it can be read, so an error can carry it.
     */
    public static function idOf(Request $request): string|int|null
    {
        $id = json_decode($request->getContent(), false)->id ?? null;

        return is_string($id) || is_int($id) ? $id : null;
    }

    /**
     * @throws McpError
     */
    public static function read(Request $request): self
    {
        $raw = json_decode($request->getContent(), false);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new McpError(McpError::PARSE, 'The body is not valid JSON.', 400);
        }

        // One message per request: batches are not part of the versions served.
        if (! $raw instanceof stdClass || ($raw->jsonrpc ?? null) !== '2.0' || ! is_string($raw->method ?? null)) {
            throw new McpError(McpError::INVALID_REQUEST, 'The body must be one JSON-RPC 2.0 request.', 400);
        }

        $body = json_decode($request->getContent(), true);
        $method = $raw->method;

        if (! property_exists($raw, 'id')) {
            if (! str_starts_with($method, 'notifications/')) {
                throw new McpError(McpError::INVALID_REQUEST, 'A request needs an id.', 400);
            }

            return new self(null, $method, [], false);
        }

        if (! is_string($raw->id) && ! is_int($raw->id)) {
            throw new McpError(McpError::INVALID_REQUEST, 'The id must be a string or a whole number.', 400);
        }

        if (isset($raw->params) && ! $raw->params instanceof stdClass) {
            throw new McpError(McpError::INVALID_PARAMS, 'params must be an object.', 400);
        }

        $params = $body['params'] ?? [];
        $meta = is_array($params['_meta'] ?? null) ? $params['_meta'] : [];
        $header = $request->header('MCP-Protocol-Version');
        $modern = array_key_exists(self::META.'protocolVersion', $meta) || $header === self::MODERN_VERSION;

        if ($modern) {
            self::checkModern($request, $method, $params, $meta, $header);
        } elseif ($method !== 'initialize' && $header !== null && ! in_array($header, self::HANDSHAKE_VERSIONS, true)) {
            throw self::unsupported($header);
        }

        return new self($raw->id, $method, $params, $modern);
    }

    public function isNotification(): bool
    {
        return $this->id === null;
    }

    /**
     * @throws McpError
     */
    public function string(string $key): string
    {
        $value = $this->params[$key] ?? null;

        if (! is_string($value) || $value === '') {
            throw new McpError(McpError::INVALID_PARAMS, "{$key} is required.");
        }

        return $value;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws McpError
     */
    public function arguments(): array
    {
        $arguments = $this->params['arguments'] ?? [];

        if (! is_array($arguments) || ($arguments !== [] && array_is_list($arguments))) {
            throw new McpError(McpError::INVALID_PARAMS, 'arguments must be an object.');
        }

        return $arguments;
    }

    /**
     * @param  array<array-key, mixed>  $params
     * @param  array<array-key, mixed>  $meta
     *
     * @throws McpError
     */
    private static function checkModern(Request $request, string $method, array $params, array $meta, ?string $header): void
    {
        $version = $meta[self::META.'protocolVersion'] ?? null;

        if (! is_string($version) || ! is_array($meta[self::META.'clientCapabilities'] ?? null)) {
            throw new McpError(McpError::INVALID_PARAMS, 'Every request must carry its protocol version and client capabilities in _meta.', 400);
        }

        $name = $params[self::NAMED[$method] ?? ''] ?? null;

        if ($header !== $version
            || $request->header('Mcp-Method') !== $method
            || (is_string($name) && self::decodeHeader($request->header('Mcp-Name')) !== $name)) {
            throw new McpError(McpError::HEADER_MISMATCH, 'The MCP headers do not match the request body.', 400);
        }

        if ($version !== self::MODERN_VERSION) {
            throw self::unsupported($version);
        }
    }

    private static function unsupported(string $requested): McpError
    {
        return new McpError(McpError::UNSUPPORTED_VERSION, 'Unsupported protocol version', 400, [
            'supported' => self::versions(),
            'requested' => $requested,
        ]);
    }

    /** Values that are not plain ASCII arrive as `=?base64?...?=`. */
    private static function decodeHeader(?string $value): ?string
    {
        if ($value !== null && preg_match('/^=\?base64\?(.*)\?=$/', $value, $matches) === 1) {
            return (string) base64_decode($matches[1], true);
        }

        return $value;
    }
}
