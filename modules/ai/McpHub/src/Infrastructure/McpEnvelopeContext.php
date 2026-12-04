<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Infrastructure;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Stateless MCP protocol envelope normalizer supporting Dual-Handshake:
 * - `2025-11-25`: external client (`initialize` + `protocolVersion`, optional `Mcp-Session-Id` ignored for state/authz)
 * - `2026-03-26`: internal canon (`initialize` or `server/discover` + `Mcp-Method`/`Mcp-Name` + `_meta`)
 * - `2026-07-28`: stateless client (`server/discover` + `_meta.protocolVersion`, strictly forbids `Mcp-Session-Id`)
 *
 * Zero server-side session state is created in PHP-FPM or Redis; any incoming `Mcp-Session-Id`
 * on legacy profiles never participates in authorization.
 */
final readonly class McpEnvelopeContext
{
    public const string VERSION_LEGACY_2025 = '2025-11-25';
    public const string VERSION_CANON_2026_03 = '2026-03-26';
    public const string VERSION_STATELESS_2026_07 = '2026-07-28';

    /** @var list<string> */
    public const array SUPPORTED_VERSIONS = [
        self::VERSION_LEGACY_2025,
        self::VERSION_CANON_2026_03,
        self::VERSION_STATELESS_2026_07,
    ];

    public const string CATALOG_MODE_PINNED = 'pinned';
    public const string CATALOG_MODE_FULL = 'full';

    public const string HEADER_CATALOG_MODE = 'FlexCrm-Mcp-Catalog-Mode';
    public const string HEADER_CATALOG_MODE_LEGACY = 'X-Mcp-Catalog-Mode';

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $meta
     */
    public function __construct(
        public int|string|null $id,
        public string $method,
        public string $protocolVersion,
        public array $params,
        public array $meta,
        public string $catalogMode = self::CATALOG_MODE_PINNED,
        public ?string $traceparent = null,
        public int $deadlineRemainingMs = 5000,
        public bool $ignoredClientSessionHeader = false,
        public ?string $clientHostScopeHash = null,
    ) {}

    /**
     * @param array<string, mixed> $envelope
     * @param array<string, string|list<string>|null> $headers
     */
    #[\NoDiscard]
    public static function fromEnvelopeAndHeaders(array $envelope, array $headers = []): self
    {
        $normalizedHeaders = self::normalizeHeaders($headers);

        if (($envelope['jsonrpc'] ?? null) !== '2.0' || ! is_string($envelope['method'] ?? null) || $envelope['method'] === '') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'mcp.invalid_request',
                detail: 'JSON-RPC 2.0 envelope requires jsonrpc="2.0" and a non-empty string method.',
                httpStatusOverride: 400,
            );
        }

        $method = $envelope['method'];
        $id = $envelope['id'] ?? null;
        if ($id !== null && ! is_int($id) && ! is_string($id)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'mcp.invalid_request',
                detail: 'JSON-RPC id must be string, integer, or null.',
                httpStatusOverride: 400,
            );
        }

        $rawParams = $envelope['params'] ?? [];
        if (! is_array($rawParams) || ($rawParams !== [] && array_is_list($rawParams))) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'mcp.invalid_params',
                detail: 'JSON-RPC params must be a JSON object.',
                httpStatusOverride: 400,
            );
        }
        /** @var array<string, mixed> $params */
        $params = $rawParams;

        $rawMeta = $params['_meta'] ?? [];
        if (! is_array($rawMeta) || ($rawMeta !== [] && array_is_list($rawMeta))) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'mcp.invalid_params',
                detail: 'MCP _meta parameter must be a JSON object when present.',
                httpStatusOverride: 400,
            );
        }
        /** @var array<string, mixed> $meta */
        $meta = $rawMeta;

        $headerVersion = $normalizedHeaders['mcp-protocol-version'] ?? null;
        $metaVersion = isset($meta['protocolVersion']) && is_string($meta['protocolVersion'])
            ? $meta['protocolVersion']
            : null;
        $initParamVersion = ($method === 'initialize' && isset($params['protocolVersion']) && is_string($params['protocolVersion']))
            ? $params['protocolVersion']
            : null;

        $resolvedVersion = $metaVersion ?? $headerVersion ?? $initParamVersion ?? self::VERSION_CANON_2026_03;

        if (! in_array($resolvedVersion, self::SUPPORTED_VERSIONS, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'mcp.unsupported_protocol_version',
                detail: sprintf('Unsupported MCP protocol version "%s".', $resolvedVersion),
                context: ['protocol_version' => $resolvedVersion],
                httpStatusOverride: 400,
            );
        }

        if ($headerVersion !== null && $metaVersion !== null && $headerVersion !== $metaVersion) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'mcp.protocol_version_mismatch',
                detail: 'MCP-Protocol-Version header conflicts with _meta.protocolVersion.',
                httpStatusOverride: 400,
            );
        }

        if ($initParamVersion !== null && ! in_array($initParamVersion, self::SUPPORTED_VERSIONS, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'mcp.unsupported_protocol_version',
                detail: sprintf('Unsupported initialize protocolVersion "%s".', $initParamVersion),
                httpStatusOverride: 400,
            );
        }

        $sessionHeader = $normalizedHeaders['mcp-session-id'] ?? null;
        if ($resolvedVersion === self::VERSION_STATELESS_2026_07) {
            if ($sessionHeader !== null && $sessionHeader !== '') {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'mcp.session_header_forbidden',
                    detail: 'Stateless MCP profile 2026-07-28 strictly forbids Mcp-Session-Id header.',
                    httpStatusOverride: 400,
                );
            }
            if ($method === 'initialize') {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'mcp.initialize_forbidden_stateless',
                    detail: 'Stateless MCP profile 2026-07-28 uses server/discover instead of initialize.',
                    httpStatusOverride: 400,
                );
            }
        }

        $headerMethod = $normalizedHeaders['mcp-method'] ?? null;
        if ($headerMethod !== null && $headerMethod !== '' && $headerMethod !== $method) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'mcp.header_mismatch',
                detail: 'Mcp-Method header does not match JSON-RPC method.',
                httpStatusOverride: 400,
            );
        }

        $headerName = $normalizedHeaders['mcp-name'] ?? null;
        if ($method === 'tools/call' && $headerName !== null && $headerName !== '') {
            $callName = is_string($params['name'] ?? null) ? $params['name'] : '';
            if ($headerName !== $callName) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'mcp.header_mismatch',
                    detail: 'Mcp-Name header does not match tools/call params.name.',
                    httpStatusOverride: 400,
                );
            }
        }

        $rawCatalogMode = $normalizedHeaders[strtolower(self::HEADER_CATALOG_MODE)]
            ?? $normalizedHeaders[strtolower(self::HEADER_CATALOG_MODE_LEGACY)]
            ?? self::CATALOG_MODE_PINNED;
        $catalogMode = strtolower(trim($rawCatalogMode, " \n\r\t\v")) === self::CATALOG_MODE_FULL
            ? self::CATALOG_MODE_FULL
            : self::CATALOG_MODE_PINNED;

        $traceparent = isset($meta['traceparent']) && is_string($meta['traceparent'])
            ? $meta['traceparent']
            : ($normalizedHeaders['traceparent'] ?? null);
        if ($traceparent !== null && preg_match('/\A00-(?!0{32}-)[0-9a-f]{32}-(?!0{16}-)[0-9a-f]{16}-[0-9a-f]{2}\z/', $traceparent) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'mcp.invalid_traceparent',
                detail: 'Malformed W3C traceparent header or _meta.traceparent.',
                httpStatusOverride: 400,
            );
        }

        $deadlineMs = 5000;
        $rawDeadline = $normalizedHeaders['flexcrm-deadline-remaining-ms'] ?? null;
        if ($rawDeadline !== null && $rawDeadline !== '') {
            if (preg_match('/\A[0-9]{1,6}\z/', $rawDeadline) !== 1) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'mcp.invalid_deadline_header',
                    detail: 'FlexCrm-Deadline-Remaining-Ms must be a positive integer.',
                    httpStatusOverride: 400,
                );
            }
            $deadlineMs = (int) $rawDeadline;
        }

        $headerHostScopeHash = $normalizedHeaders['flexcrm-host-scope-hash'] ?? null;
        $metaHostScopeHash = isset($meta['hostScopeHash']) && is_string($meta['hostScopeHash'])
            ? $meta['hostScopeHash']
            : null;
        if ($headerHostScopeHash !== null && $headerHostScopeHash !== ''
            && $metaHostScopeHash !== null && $metaHostScopeHash !== ''
            && ! hash_equals($headerHostScopeHash, $metaHostScopeHash)) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'mcp.scope_epoch_stale',
                detail: 'FlexCrm-Host-Scope-Hash header conflicts with _meta.hostScopeHash.',
                httpStatusOverride: 409,
            );
        }
        $clientHostScopeHash = ($metaHostScopeHash !== null && $metaHostScopeHash !== '')
            ? $metaHostScopeHash
            : (($headerHostScopeHash !== null && $headerHostScopeHash !== '') ? $headerHostScopeHash : null);

        return new self(
            id: $id,
            method: $method,
            protocolVersion: $resolvedVersion,
            params: $params,
            meta: $meta,
            catalogMode: $catalogMode,
            traceparent: $traceparent,
            deadlineRemainingMs: $deadlineMs,
            ignoredClientSessionHeader: $sessionHeader !== null && $sessionHeader !== '',
            clientHostScopeHash: $clientHostScopeHash,
        );
    }

    /**
     * Normalizes incoming envelope to `2026-03-26` upstream `KnowKit\Bridge\Mcp\Server\StatelessMcpServer` format.
     *
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function toUpstreamServerRequest(): array
    {
        $upstreamMethod = $this->method === 'initialize' ? 'server/discover' : $this->method;

        return [
            'jsonrpc' => '2.0',
            'id' => $this->id,
            'method' => $upstreamMethod,
            'params' => $this->params,
        ];
    }

    /**
     * @param array<string, string|list<string>|null> $headers
     * @return array<string, string>
     */
    private static function normalizeHeaders(array $headers): array
    {
        $normalized = [];
        foreach ($headers as $name => $value) {
            $lower = strtolower($name);
            if (is_array($value)) {
                if (count($value) > 1) {
                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'mcp.duplicate_header',
                        detail: sprintf('Duplicate HTTP header "%s" is forbidden.', $name),
                        httpStatusOverride: 400,
                    );
                }
                $first = $value[0] ?? null;
                if (is_string($first)) {
                    $normalized[$lower] = $first;
                }

                continue;
            }
            if (is_string($value)) {
                $normalized[$lower] = $value;
            }
        }

        return $normalized;
    }
}
