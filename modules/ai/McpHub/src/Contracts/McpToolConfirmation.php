<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Contracts;

/** Approval attested by the trusted MCP issuer for the authenticated subject and role. */
final readonly class McpToolConfirmation
{
    public function __construct(
        public string $toolName,
        public string $contractHash,
        public string $argumentsFingerprint,
        public string $idempotencyKey,
        public int $issuedAt,
        public int $expiresAt,
    ) {}
}
