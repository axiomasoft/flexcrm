<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Queries;

use FlexCrm\Modules\DocumentVault\Domain\LegalHold\LegalHoldRepository;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Evaluates active LegalHolds for up to 500 targets in 1 Read CTE (`<= 8 ms`,
 * `Wire #9`, `files.legal_hold.evaluate_batch`).
 */
#[Operation(
    id: 'files.legal_hold.evaluate_batch',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'Evaluate active legal holds for up to 500 targets in a single read CTE.',
)]
#[ExposeWire(
    path: '/internal/v1/files/legal-holds/evaluate-batch',
    allowedCallers: ['central', 'crm', 'messenger', 'files'],
    mutation: false,
)]
#[RequiresPermission('files.legal_hold.read')]
#[RequiresEntitlement(appSlot: 'plan:base')]
final readonly class EvaluateLegalHoldBatchQuery
{
    public const int MAX_BATCH_SIZE = 500;
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    /** @var list<string> */
    private const array TARGET_TYPES = ['node', 'folder_subtree', 'entity_drive', 'blob_pointer'];

    public function __construct(private LegalHoldRepository $holds) {}

    #[\NoDiscard]
    public function execute(EvaluateLegalHoldBatchInput $input, OperationContext $ctx): EvaluateLegalHoldBatchOutput
    {
        if ($input->accountId !== null && strcasecmp($input->accountId, $ctx->accountId->value) !== 0) {
            throw DocumentVaultProblems::fromCode('tenant_mismatch', 403, detail: 'Tenant account binding mismatch.');
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw DocumentVaultProblems::fromCode('scope_required', 403);
        if ($input->companyId !== null && strcasecmp($input->companyId, $companyId) !== 0) {
            throw DocumentVaultProblems::fromCode('tenant_mismatch', 403, detail: 'Tenant company binding mismatch.');
        }

        $count = count($input->targets);
        if ($count < 1 || $count > self::MAX_BATCH_SIZE) {
            throw DocumentVaultProblems::fromCode(
                'batch_limit_exceeded',
                400,
                detail: sprintf('Target batch must contain between 1 and %d items.', self::MAX_BATCH_SIZE),
            );
        }

        $normalized = [];
        foreach ($input->targets as $target) {
            $type = $target['target_type'] ?? 'node';
            $id = $target['target_id'] ?? '';
            if (! in_array($type, self::TARGET_TYPES, true) || preg_match(self::UUID_PATTERN, $id) !== 1) {
                throw DocumentVaultProblems::fromCode('validation_failed', 422, detail: 'Every target must have a valid target_type and UUID target_id.');
            }
            $normalized[] = ['target_type' => $type, 'target_id' => strtolower($id)];
        }

        $evaluated = $this->holds->evaluateBatch($ctx->accountId->value, $companyId, $normalized);

        $heldTargetIds = [];
        $items = [];
        foreach ($normalized as $target) {
            $key = $target['target_type'].':'.$target['target_id'];
            $entry = $evaluated[$key] ?? [
                'held' => false,
                'hold_ids' => [],
                'hold_categories' => [],
                'max_retain_until' => null,
            ];
            if ($entry['held']) {
                $heldTargetIds[] = $target['target_id'];
            }
            $items[] = new LegalHoldBatchItemDto(
                targetType: $target['target_type'],
                targetId: $target['target_id'],
                held: $entry['held'],
                holdIds: $entry['hold_ids'],
                holdCategories: $entry['hold_categories'],
                maxRetainUntilIso: $entry['max_retain_until'],
            );
        }

        return new EvaluateLegalHoldBatchOutput(
            heldTargetIds: array_values(array_unique($heldTargetIds)),
            items: $items,
        );
    }
}

final readonly class EvaluateLegalHoldBatchInput
{
    /**
     * @param list<array{target_type: string, target_id: string}> $targets
     */
    public function __construct(
        public array $targets,
        public ?string $accountId = null,
        public ?string $companyId = null,
    ) {}
}

final readonly class LegalHoldBatchItemDto
{
    /**
     * @param list<string> $holdIds
     * @param list<string> $holdCategories
     */
    public function __construct(
        public string $targetType,
        public string $targetId,
        public bool $held,
        public array $holdIds,
        public array $holdCategories,
        public ?string $maxRetainUntilIso,
    ) {}
}

final readonly class EvaluateLegalHoldBatchOutput
{
    /**
     * @param list<string> $heldTargetIds
     * @param list<LegalHoldBatchItemDto> $items
     */
    public function __construct(
        public array $heldTargetIds,
        public array $items,
    ) {}
}
