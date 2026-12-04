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

final readonly class AifinaListJournalEntriesInput
{
    public function __construct(
        public string $periodStart,
        public string $periodEnd,
        public ?string $accountCode = null,
        public ?string $cursor = null,
        public int $limit = 25,
    ) {}
}

final readonly class AifinaJournalEntryItemOutput
{
    public function __construct(
        public string $entryId,
        public string $postingDate,
        public string $debitAccount,
        public string $creditAccount,
        public int $amountMinor,
    ) {}
}

final readonly class AifinaListJournalEntriesOutput
{
    /**
     * @param list<AifinaJournalEntryItemOutput> $entries
     */
    public function __construct(
        public array $entries,
        public ?string $nextCursor = null,
    ) {}
}

#[Operation(
    id: 'aifina.ledger.list_journal_entries',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'List general ledger posting entries in iFina via Proxyma MCP seam',
)]
#[ExposeMcp(
    name: 'aifina_list_journal_entries',
    description: 'List general ledger posting entries in iFina filtered by date range and account code.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
    openWorldHint: true,
    pinnedDiscovery: false,
)]
#[RequiresEntitlement(featureKey: 'aifina.core.enabled', appSlot: 'app:accounting', requiresUserSeat: true)]
#[RequiresPermission('aifina.ledger.view')]
final readonly class AifinaListJournalEntriesQuery
{
    public const string TOOL_NAME = 'aifina_list_journal_entries';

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
        AifinaListJournalEntriesInput $input,
        OperationContext $ctx,
    ): AifinaListJournalEntriesOutput {
        $scope = $this->resolveScope($ctx);
        $nowNs = $this->monotonicClock !== null ? (int) ($this->monotonicClock)() : (int) hrtime(true);

        return $this->executeWithScope($input, $scope, $ctx->deadlineMonotonicNs, max(0, $nowNs));
    }

    #[\NoDiscard]
    public function executeWithScope(
        AifinaListJournalEntriesInput $input,
        FlexMcpScopeContext $scope,
        int $deadlineMonotonicNs,
        int $nowMonotonicNs,
    ): AifinaListJournalEntriesOutput {
        $args = [
            'period_start' => $input->periodStart,
            'period_end' => $input->periodEnd,
            'limit' => $input->limit,
        ];
        if ($input->accountCode !== null) {
            $args['account_code'] = $input->accountCode;
        }
        if ($input->cursor !== null) {
            $args['cursor'] = $input->cursor;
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
        $rawEntries = is_array($content['entries'] ?? null) ? $content['entries'] : [];
        $items = [];
        foreach ($rawEntries as $row) {
            if (! is_array($row)) {
                continue;
            }
            $items[] = new AifinaJournalEntryItemOutput(
                entryId: (string) ($row['entry_id'] ?? ''),
                postingDate: (string) ($row['posting_date'] ?? ''),
                debitAccount: (string) ($row['debit_account'] ?? ''),
                creditAccount: (string) ($row['credit_account'] ?? ''),
                amountMinor: isset($row['amount_minor']) ? (int) $row['amount_minor'] : 0,
            );
        }

        return new AifinaListJournalEntriesOutput(
            entries: $items,
            nextCursor: isset($content['next_cursor']) && is_string($content['next_cursor']) ? $content['next_cursor'] : null,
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
