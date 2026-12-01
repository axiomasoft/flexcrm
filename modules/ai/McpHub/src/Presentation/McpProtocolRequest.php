<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Presentation;

use FlexCrm\Modules\McpHub\Contracts\McpDeadline;
use FlexCrm\Modules\McpHub\Infrastructure\Wire\McpDeadlineAdmission;
use FlexCrm\Modules\McpHub\Contracts\CanonicalJson;
use FlexCrm\Modules\McpHub\Contracts\McpFailure;
use Illuminate\Http\Request;
use InvalidArgumentException;
use JsonException;
use stdClass;

final readonly class McpProtocolRequest
{
    public const string PRIMARY_PROTOCOL_VERSION = '2026-07-28';
    public const string LEGACY_PROTOCOL_VERSION = '2025-11-25';
    public const array SUPPORTED_PROTOCOL_VERSIONS = [self::PRIMARY_PROTOCOL_VERSION, self::LEGACY_PROTOCOL_VERSION];

    /** @param array<string, string> $headers */
    private function __construct(
        public int|string|null $id,
        public string $method,
        public string $revision,
        public stdClass $params,
        public array $headers,
        public McpDeadline $deadline,
        public ?string $traceparent,
    ) {}

    public static function header(Request $request, string $name, ?McpFailure $failure = null): ?string
    {
        $values = $request->headers->all($name);
        if (count($values) > 1) {
            throw $failure ?? new McpFailure('mcp_header_mismatch', 400, -32020);
        }

        return $values[0] ?? null;
    }

    public static function negotiateRevision(Request $request): string
    {
        $revision = self::header($request, 'MCP-Protocol-Version', new McpFailure('unsupported_mcp_protocol_version'));
        if ($revision === null || !in_array($revision, self::SUPPORTED_PROTOCOL_VERSIONS, true)) {
            throw new McpFailure('unsupported_mcp_protocol_version');
        }

        return $revision;
    }

    public static function fromHttp(Request $request, CanonicalJson $jcs, int $startedAt, string $revision): self
    {
        $raw = $request->getContent();
        if (strlen($raw) > 131072) {
            throw new McpFailure('request_too_large', 413);
        }
        try {
            $jcs->canonicalize($raw);
            $body = json_decode($raw, depth: 64, flags: JSON_THROW_ON_ERROR);
        } catch (InvalidArgumentException|JsonException) {
            throw new McpFailure('parse_error', 400, -32700);
        }
        $id = $body->id ?? null;
        if (!$body instanceof stdClass || ($body->jsonrpc ?? null) !== '2.0' || !is_string($body->method ?? null)
            || (!is_int($id) && !is_string($id) && $id !== null)) {
            throw new McpFailure('invalid_request', 400, -32600);
        }
        $params = property_exists($body, 'params') ? $body->params : new stdClass();
        if (!$params instanceof stdClass) {
            throw new McpFailure('invalid_params', rpcId: $id);
        }

        $legacy = $revision === self::LEGACY_PROTOCOL_VERSION;
        $method = self::header($request, 'Mcp-Method');
        $name = self::header($request, 'Mcp-Name');
        $isCall = $body->method === 'tools/call';
        if ((!$legacy || $method !== null) && $method !== $body->method
            || ($isCall && (!$legacy || $name !== null)
                && ($name === null || $name === '' || $name !== ($params->name ?? null)))
            || (!$isCall && $name !== null && (!$legacy || $body->method !== 'tools/list'))) {
            throw new McpFailure('mcp_header_mismatch', 400, -32020, $id);
        }
        if ($body->method === 'initialize' && (!$legacy || (property_exists($params, 'protocolVersion')
            && $params->protocolVersion !== $revision))) {
            throw new McpFailure('unsupported_mcp_protocol_version', rpcId: $id);
        }

        $deadline = McpDeadlineAdmission::admit(self::header($request, 'FlexCrm-Deadline-Remaining-Ms'), $startedAt);

        $meta = property_exists($params, '_meta') ? $params->_meta : new stdClass();
        $trace = $meta->traceparent ?? null;
        if (!$meta instanceof stdClass || ($trace !== null && (!is_string($trace) || preg_match('/\A00-(?!0{32}-)[0-9a-f]{32}-(?!0{16}-)[0-9a-f]{16}-[0-9a-f]{2}\z/', $trace) !== 1))) {
            throw new McpFailure('invalid_traceparent', rpcId: $id);
        }

        // Legacy list's optional name is consumed at the host boundary.
        return new self($id, $body->method, $revision, $params, array_filter([
            'mcp-protocol-version' => $revision,
            'mcp-method' => $method,
            'mcp-name' => $isCall ? $name : null,
        ], static fn (?string $value): bool => $value !== null), $deadline, $trace);
    }

    /** @return array<string, mixed> */
    public function upstreamEnvelope(): array
    {
        // Typed arguments are retained by the host call adapter for 2020-12 validation.
        $params = get_object_vars($this->params);
        unset($params['arguments']);

        return ['jsonrpc' => '2.0', 'id' => $this->id, 'method' => $this->method, 'params' => $params];
    }
}
