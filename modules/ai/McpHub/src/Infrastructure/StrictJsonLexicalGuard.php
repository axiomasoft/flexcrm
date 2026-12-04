<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Infrastructure;

use FlexChassis\Kernel\Json\DuplicateJsonKeyException;
use FlexChassis\Kernel\Json\JsonObject;
use FlexChassis\Kernel\Json\StreamingJsonLexer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use JsonException;

/**
 * S02 / W9 lexical JSON guard executed strictly before `json_decode()`.
 *
 * Scans raw UTF-8 JSON bytes and rejects duplicate object keys at any nesting depth
 * with HTTP 400 `mcp.duplicate_json_key`.
 */
final readonly class StrictJsonLexicalGuard
{
    public const int MAX_PAYLOAD_BYTES = 131_072;

    public static function assertNoDuplicateKeys(string $rawBody): void
    {
        if ($rawBody === '') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'mcp.invalid_json',
                detail: 'Empty JSON request body is not allowed.',
                httpStatusOverride: 400,
            );
        }

        if (strlen($rawBody) > self::MAX_PAYLOAD_BYTES) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'mcp.request_too_large',
                detail: 'MCP JSON-RPC payload exceeds maximum 128 KiB boundary.',
                httpStatusOverride: 413,
            );
        }

        try {
            StreamingJsonLexer::scan($rawBody, false);
        } catch (DuplicateJsonKeyException $exception) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'mcp.duplicate_json_key',
                detail: 'Duplicate JSON object keys are strictly forbidden (RFC 8785 / S02).',
                httpStatusOverride: 400,
                previous: $exception,
            );
        } catch (JsonException $exception) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'mcp.invalid_json',
                detail: 'Malformed UTF-8 or JSON syntax in MCP payload.',
                httpStatusOverride: 400,
                previous: $exception,
            );
        }
    }

    /**
     * Lexically scans for duplicate keys before decoding into an associative array,
     * requiring the root JSON value to be a JSON object `{...}`.
     *
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public static function decodeStrictObject(string $rawBody): array
    {
        if ($rawBody === '' || strlen($rawBody) > self::MAX_PAYLOAD_BYTES) {
            self::assertNoDuplicateKeys($rawBody);
        }

        try {
            $scanned = StreamingJsonLexer::scan($rawBody, false);
        } catch (DuplicateJsonKeyException $exception) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'mcp.duplicate_json_key',
                detail: 'Duplicate JSON object keys are strictly forbidden (RFC 8785 / S02).',
                httpStatusOverride: 400,
                previous: $exception,
            );
        } catch (JsonException $exception) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'mcp.invalid_json',
                detail: 'Malformed UTF-8 or JSON syntax in MCP payload.',
                httpStatusOverride: 400,
                previous: $exception,
            );
        }

        if (! $scanned instanceof JsonObject) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'mcp.invalid_request',
                detail: 'MCP JSON-RPC envelope root must be a JSON object.',
                httpStatusOverride: 400,
            );
        }

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($rawBody, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'mcp.invalid_json',
                detail: 'JSON nesting depth or syntax error in MCP payload.',
                httpStatusOverride: 400,
                previous: $exception,
            );
        }

        if (! is_array($decoded)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'mcp.invalid_request',
                detail: 'MCP JSON-RPC envelope root must decode to an associative map.',
                httpStatusOverride: 400,
            );
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
