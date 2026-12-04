<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class EvaluateAccessCheckItem
{
    public function __construct(
        public string $permissionKey,
        public string $intent = 'read',
        public ?string $targetCompanyId = null,
        public ?string $targetDeptLtree = null,
        public ?string $resourceRef = null,
        public ?string $stageId = null,
        public ?string $fieldName = null,
    ) {}
}

final readonly class EvaluateAccessBatchInput
{
    /**
     * @param list<EvaluateAccessCheckItem> $checks
     */
    public function __construct(
        public array $checks,
        public ?int $expectedRevEpoch = null,
    ) {}
}

final readonly class EvaluateAccessCheckDecision
{
    public function __construct(
        public int $index,
        public string $permissionKey,
        public bool $allowed,
        public bool $isReadOnlyDegraded,
        public ?string $deniedAtContour,
        public ?string $denyReason,
    ) {}
}

final readonly class EvaluateAccessBatchOutput
{
    /**
     * @param list<EvaluateAccessCheckDecision> $decisions
     */
    public function __construct(
        public array $decisions,
        public int $checkedCount,
        public int $remainingBudgetMs,
    ) {}
}

#[Operation(
    id: 'access.decisions.evaluate_batch',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Evaluate up to 100 authorization checks in a single signed Wire batch call.',
)]
#[ExposeWire(
    path: '/internal/v1/crm/access/evaluate-batch',
    allowedCallers: ['central', 'files', 'messenger', 'feed', 'ai'],
    mutation: false,
    method: HttpMethod::POST,
    minCallerBudgetMs: 201,
    minReceiverBudgetMs: 151,
)]
#[RequiresPermission('wire.crm.access_evaluate')]
final readonly class EvaluateAccessBatchQuery
{
    public const int MAX_BATCH_SIZE = 100;
    public const int MIN_RECEIVER_BUDGET_MS = 151;

    public function __construct(
        private ExplainDecisionQuery $explainer,
    ) {}

    #[\NoDiscard]
    public function execute(EvaluateAccessBatchInput $in, OperationContext $ctx): EvaluateAccessBatchOutput
    {
        $nowNs = hrtime(true);
        $remainingMs = intdiv($ctx->deadlineMonotonicNs - $nowNs, 1_000_000);
        if ($remainingMs < self::MIN_RECEIVER_BUDGET_MS) {
            throw new DomainProblem(
                category: ProblemCategory::Timeout,
                errorCode: 'protocol.deadline_exceeded',
                detail: sprintf(
                    'Wire receiver deadline budget %dms is below minimum %dms.',
                    max(0, $remainingMs),
                    self::MIN_RECEIVER_BUDGET_MS,
                ),
                context: ['remaining_ms' => max(0, $remainingMs), 'min_receiver_budget_ms' => self::MIN_RECEIVER_BUDGET_MS],
                retryable: true,
                httpStatusOverride: 504,
            );
        }

        $count = count($in->checks);
        if ($count === 0 || $count > self::MAX_BATCH_SIZE) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'access.batch_limit_exceeded',
                detail: sprintf('Batch check count must be between 1 and %d (received %d).', self::MAX_BATCH_SIZE, $count),
                context: ['count' => $count, 'max' => self::MAX_BATCH_SIZE],
            );
        }

        $decisions = [];
        foreach ($in->checks as $index => $check) {
            $explained = $this->explainer->execute(
                new ExplainDecisionInput(
                    permissionKey: $check->permissionKey,
                    intent: $check->intent,
                    targetCompanyId: $check->targetCompanyId,
                    targetDeptLtree: $check->targetDeptLtree,
                    resourceRef: $check->resourceRef,
                    stageId: $check->stageId,
                    fieldName: $check->fieldName,
                    expectedRevEpoch: $in->expectedRevEpoch,
                ),
                $ctx,
            );

            $decisions[] = new EvaluateAccessCheckDecision(
                index: $index,
                permissionKey: $check->permissionKey,
                allowed: $explained->allowed,
                isReadOnlyDegraded: $explained->isReadOnlyDegraded,
                deniedAtContour: $explained->deniedAtContour,
                denyReason: $explained->denyReason,
            );
        }

        return new EvaluateAccessBatchOutput(
            decisions: $decisions,
            checkedCount: count($decisions),
            remainingBudgetMs: $remainingMs,
        );
    }
}
