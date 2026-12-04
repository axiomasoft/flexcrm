<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Domain\ValueObjects;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Immutable manifest-pinned external MCP tool specification with RFC 8785 JCS `schema_sha256`.
 */
final readonly class ExternalMcpPinnedTool
{
    public const string TOOL_NAME_PATTERN = '/\A(?!mcp__)[a-z][a-z0-9_]{2,63}\z/';
    public const string SHA256_HEX_PATTERN = '/\A[0-9a-f]{64}\z/';

    /** @var list<string> */
    public const array HITL_POLICIES = [
        'always_confirm',
        'confirm_on_write',
        'auto_read_only_verified',
    ];

    public string $schemaSha256;

    public function __construct(
        public string $name,
        string $schemaSha256,
        public string $effectiveHitlPolicy = 'always_confirm',
        public bool $declaredReadOnly = false,
        public string $requiredPermission = '',
    ) {
        if (preg_match(self::TOOL_NAME_PATTERN, $this->name) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.invalid_pinned_tool_name',
                detail: sprintf('Pinned MCP tool name "%s" violates CF-09 pattern.', $this->name),
            );
        }

        $normalizedHash = str_starts_with($schemaSha256, 'jcs-sha256-v1:')
            ? substr($schemaSha256, strlen('jcs-sha256-v1:'))
            : $schemaSha256;
        $normalizedHash = strtolower(trim($normalizedHash));

        if (preg_match(self::SHA256_HEX_PATTERN, $normalizedHash) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.invalid_pinned_tool_hash',
                detail: sprintf('Pinned MCP tool "%s" schema_sha256 must be 64 lowercase hex characters.', $this->name),
            );
        }
        $this->schemaSha256 = $normalizedHash;

        if (! in_array($this->effectiveHitlPolicy, self::HITL_POLICIES, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.invalid_pinned_tool_hitl_policy',
                detail: sprintf('Unsupported effective_hitl_policy "%s".', $this->effectiveHitlPolicy),
            );
        }
    }

    /**
     * Computes RFC 8785 JCS SHA-256 over `{name, description, inputSchema}`.
     *
     * @param array<string, mixed> $inputSchema
     */
    #[\NoDiscard]
    public static function computeSchemaSha256(
        string $name,
        string $description,
        array $inputSchema,
        ?JcsCanonicalizer $canonicalizer = null,
    ): string {
        $jcs = $canonicalizer ?? new JcsCanonicalizer();
        $canonical = $jcs->canonicalizeValue([
            'name' => $name,
            'description' => $description,
            'inputSchema' => $inputSchema,
        ], true);

        return hash('sha256', $canonical);
    }
}
