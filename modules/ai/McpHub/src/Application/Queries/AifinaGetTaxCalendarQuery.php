<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Application\Queries;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\McpHub\Application\Services\WireOperationMcpExecutor;
use FlexCrm\Modules\McpHub\Domain\Context\FlexMcpScopeContext;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class AifinaGetTaxCalendarInput
{
    public function __construct(
        public int $taxYear,
        public ?int $quarter = null,
    ) {}
}

final readonly class AifinaTaxDeadlineOutput
{
    public function __construct(
        public string $taxCode,
        public string $dueDate,
        public int $accruedAmountMinor,
        public string $filingStatus,
    ) {}
}

final readonly class AifinaGetTaxCalendarOutput
{
    /**
     * @param list<AifinaTaxDeadlineOutput> $deadlines
     */
    public function __construct(
        public int $taxYear,
        public array $deadlines,
    ) {}
}

#[Operation(
    id: 'aifina.tax.get_calendar',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Read upcoming statutory tax deadlines and accrued minor-unit obligations from iFina via Proxyma MCP seam',
)]
#[ExposeMcp(
    name: 'aifina_get_tax_calendar',
    description: 'Read upcoming statutory tax deadlines and accrued minor-unit obligations from iFina.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
    openWorldHint: true,
    pinnedDiscovery: false,
)]
#[RequiresEntitlement(featureKey: 'aifina.core.enabled', appSlot: 'app:accounting', requiresUserSeat: true)]
#[RequiresPermission('aifina.tax.view')]
final readonly class AifinaGetTaxCalendarQuery
{
    public const string TOOL_NAME = 'aifina_get_tax_calendar';

    /**
     * @param ?Closure(OperationContext): FlexMcpScopeContext $scopeResolver
     * @param ?Closure(): int $monotonicClock
     */
    public function __construct(
        private WireOperationMcpExecutor $executor,
        private ?Closure $scopeResolver = null,
        private ?Closure $monotonicClock = null,
    ) {}

    #[\NoDiscard]
    public function execute(
        AifinaGetTaxCalendarInput $input,
        OperationContext $ctx,
    ): AifinaGetTaxCalendarOutput {
        $scope = $this->resolveScope($ctx);
        $nowNs = $this->monotonicClock !== null ? (int) ($this->monotonicClock)() : (int) hrtime(true);

        return $this->executeWithScope($input, $scope, $ctx->deadlineMonotonicNs, max(0, $nowNs));
    }

    #[\NoDiscard]
    public function executeWithScope(
        AifinaGetTaxCalendarInput $input,
        FlexMcpScopeContext $scope,
        int $deadlineMonotonicNs,
        int $nowMonotonicNs,
    ): AifinaGetTaxCalendarOutput {
        $args = ['tax_year' => $input->taxYear];
        if ($input->quarter !== null) {
            $args['quarter'] = $input->quarter;
        }

        $result = $this->executor->execute(
            scope: $scope,
            toolName: self::TOOL_NAME,
            rawArguments: $args,
            deadlineMonotonicNs: $deadlineMonotonicNs,
            nowMonotonicNs: $nowMonotonicNs,
        );

        /** @var array<string, mixed> $content */
        $content = is_array($result['structuredContent'] ?? null) ? $result['structuredContent'] : [];
        $rawDeadlines = is_array($content['deadlines'] ?? null) ? $content['deadlines'] : [];
        $items = [];
        foreach ($rawDeadlines as $row) {
            if (! is_array($row)) {
                continue;
            }
            $items[] = new AifinaTaxDeadlineOutput(
                taxCode: (string) ($row['tax_code'] ?? ''),
                dueDate: (string) ($row['due_date'] ?? ''),
                accruedAmountMinor: isset($row['accrued_amount_minor']) ? (int) $row['accrued_amount_minor'] : 0,
                filingStatus: (string) ($row['filing_status'] ?? 'scheduled'),
            );
        }

        return new AifinaGetTaxCalendarOutput(
            taxYear: $input->taxYear,
            deadlines: $items,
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
