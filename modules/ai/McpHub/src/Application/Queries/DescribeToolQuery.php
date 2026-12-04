<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Application\Queries;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\McpHub\Application\Services\DynamicToolsetCatalog;
use FlexCrm\Modules\McpHub\Application\Services\WireOperationMcpExecutor;
use FlexCrm\Modules\McpHub\Domain\Context\FlexMcpScopeContext;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class DescribeToolInput
{
    public function __construct(
        public string $toolName,
    ) {}
}

final readonly class DescribeToolOutput
{
    public function __construct(
        public string $toolName,
        public string $logicalTool,
        public string $description,
        public string $riskMode,
        public string $confirmationMode,
        public ?int $confirmationTtlSeconds,
        public bool $fourEyesRequired,
        public string $inputSchemaJson,
        public string $outputSchemaJson,
        public string $contractHash,
    ) {}
}

#[Operation(
    id: 'mcp.catalog.describe_tool',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Return full JSON Schema 2020-12 and HITL policy for an authorized MCP tool (mcp.describe_tool)',
)]
#[ExposeMcp(
    name: 'mcp_describe_tool',
    description: 'Return full JSON Schema 2020-12 input/output contracts and HITL policy for an authorized MCP tool.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
    openWorldHint: false,
    pinnedDiscovery: true,
)]
#[RequiresEntitlement(featureKey: 'ai.mcp.enabled', appSlot: 'plan:base')]
#[RequiresPermission('ai.mcp.discover')]
final readonly class DescribeToolQuery
{
    public const string LOGICAL_TOOL = 'mcp.describe_tool';

    /**
     * @param ?Closure(OperationContext): FlexMcpScopeContext $scopeResolver
     * @param ?Closure(): int $monotonicClock
     */
    public function __construct(
        private DynamicToolsetCatalog $catalog,
        private ?Closure $scopeResolver = null,
        private ?Closure $monotonicClock = null,
    ) {}

    #[\NoDiscard]
    public function execute(DescribeToolInput $input, OperationContext $ctx): DescribeToolOutput
    {
        $scope = $this->resolveScope($ctx);
        $nowNs = $this->monotonicClock !== null ? (int) ($this->monotonicClock)() : (int) hrtime(true);
        $remainingMs = $ctx->remainingBudgetMs(max(0, $nowNs));
        if ($remainingMs < WireOperationMcpExecutor::MIN_WIRE_DEADLINE_MS) {
            throw new DomainProblem(
                category: ProblemCategory::Timeout,
                errorCode: 'wire.deadline_exceeded',
                detail: sprintf('Monotonic WireDeadlineBudget (%dms) is below minimum %dms (S03).', $remainingMs, WireOperationMcpExecutor::MIN_WIRE_DEADLINE_MS),
                httpStatusOverride: 504,
            );
        }

        return $this->executeWithScope($input, $scope);
    }

    #[\NoDiscard]
    public function executeWithScope(DescribeToolInput $input, FlexMcpScopeContext $scope): DescribeToolOutput
    {
        $this->catalog->assertLiveScopeFresh($scope);
        $descriptor = $this->catalog->authorizeToolCall($scope, $input->toolName);
        /** @var array<string, mixed> $policy */
        $policy = is_array($descriptor['confirmation_policy'] ?? null) ? $descriptor['confirmation_policy'] : [];

        return new DescribeToolOutput(
            toolName: (string) $descriptor['name'],
            logicalTool: (string) $descriptor['x-flexcrm-logical-tool'],
            description: (string) $descriptor['description'],
            riskMode: (string) $descriptor['risk_mode'],
            confirmationMode: (string) ($policy['mode'] ?? 'none'),
            confirmationTtlSeconds: is_int($policy['ttl_seconds'] ?? null) ? $policy['ttl_seconds'] : null,
            fourEyesRequired: (bool) ($policy['four_eyes_required'] ?? false),
            inputSchemaJson: json_encode($descriptor['input_schema'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            outputSchemaJson: json_encode($descriptor['output_schema'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            contractHash: (string) $descriptor['contract_hash'],
        );
    }

    private function resolveScope(OperationContext $ctx): FlexMcpScopeContext
    {
        if ($this->scopeResolver === null) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'mcp.scope_context_required',
                detail: sprintf('%s::execute() requires an authoritative FlexMcpScopeContext resolver (fail-closed S08/S11).', self::class),
                httpStatusOverride: 401,
            );
        }

        $scope = ($this->scopeResolver)($ctx);
        if ($scope->accountId !== $ctx->accountId->value || $scope->actorId !== $ctx->actorUserId->value) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'mcp.scope_context_mismatch',
                detail: 'Resolved FlexMcpScopeContext does not match OperationContext boundary identity.',
                httpStatusOverride: 403,
            );
        }

        return $scope;
    }
}
