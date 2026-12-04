<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Queries;

use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\NodeRepository;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * EntityAuthority #3 (`files.entities.exists_batch`) — existence & 402-ФЗ/152-ФЗ LegalHold probe
 * for system integrity / erasure workers (`1..100` items).
 */
#[Operation(
    id: 'files.entities.exists_batch',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'Check existence and 402-FZ/152-FZ LegalHold state of 1..100 Files entities.',
)]
#[ExposeWire(
    path: '/internal/v1/files/entities/exists-batch',
    allowedCallers: ['crm', 'messenger', 'feed', 'ai', 'central'],
    mutation: false,
)]
#[RequiresPermission('wire.entities.exists')]
#[RequiresEntitlement(appSlot: 'plan:base')]
final readonly class CheckFilesExistBatchQuery
{
    public const int MAX_BATCH_SIZE = 100;
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    public function __construct(private NodeRepository $nodes) {}

    #[\NoDiscard]
    public function execute(CheckFilesExistBatchInput $input, OperationContext $ctx): CheckFilesExistBatchOutput
    {
        $remainingMs = $ctx->remainingBudgetMs((int) hrtime(true));
        if ($remainingMs < WireDeadlineBudget::RECEIVER_MIN_MS) {
            throw DocumentVaultProblems::fromCode('deadline_exceeded', 504, retryable: true);
        }

        $count = count($input->nodeIds);
        if ($count < 1 || $count > self::MAX_BATCH_SIZE) {
            throw DocumentVaultProblems::fromCode('invalid_batch_size', 400);
        }

        foreach ($input->nodeIds as $nodeId) {
            if (preg_match(self::UUID_PATTERN, $nodeId) !== 1) {
                throw DocumentVaultProblems::fromCode('validation_failed', 422, detail: 'Every nodeId must be a valid UUID.');
            }
        }

        $companyId = $ctx->activeCompanyId?->value ?? '';
        $statusMap = $this->nodes->checkExistsBatch($ctx->accountId->value, $companyId, $input->nodeIds);

        $existingIds = [];
        $results = [];
        foreach ($input->nodeIds as $nodeId) {
            $entry = $statusMap[$nodeId] ?? ['exists' => false, 'legal_hold_active' => false];
            if ($entry['exists']) {
                $existingIds[] = $nodeId;
            }
            $results[] = new FilesEntityExistsItemDto(
                nodeId: $nodeId,
                exists: $entry['exists'],
                legalHoldActive: $entry['legal_hold_active'],
            );
        }

        return new CheckFilesExistBatchOutput($existingIds, $results);
    }
}

final readonly class CheckFilesExistBatchInput
{
    /**
     * @param list<string> $nodeIds
     */
    public function __construct(public array $nodeIds) {}
}

final readonly class FilesEntityExistsItemDto
{
    public function __construct(
        public string $nodeId,
        public bool $exists,
        public bool $legalHoldActive,
    ) {}
}

final readonly class CheckFilesExistBatchOutput
{
    /**
     * @param list<string> $existingIds
     * @param list<FilesEntityExistsItemDto> $items
     */
    public function __construct(
        public array $existingIds,
        public array $items,
    ) {}
}
