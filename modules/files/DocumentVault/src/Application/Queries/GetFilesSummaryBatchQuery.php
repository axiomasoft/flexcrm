<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Queries;

use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\NodeRepository;
use FlexCrm\Modules\DocumentVault\Domain\Guards\FlexCrmDrivePermissionGuard;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Entity\EntityRef;
use FlexCrm\Sdk\Entity\EntitySummaryItem;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * EntityAuthority #2 (`files.entities.get_summary_batch`) — FLS-projected preview cards for 1..100 Files entities.
 *
 * When the caller holds `plan:base` without the Files module feature/seat, degrades gracefully to
 * {@see EntitySummaryItem} with `redactedBadge: true` (`RedactedEntityBadge`, never 403).
 */
#[Operation(
    id: 'files.entities.get_summary_batch',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'Return FLS-projected preview cards or RedactedEntityBadge for 1..100 Files entities.',
)]
#[ExposeWire(
    path: '/internal/v1/files/entities/get-summary-batch',
    allowedCallers: ['crm', 'messenger', 'feed', 'ai'],
    mutation: false,
)]
#[RequiresPermission('wire.entities.get_summary')]
#[RequiresEntitlement(appSlot: 'plan:base')]
final readonly class GetFilesSummaryBatchQuery
{
    public const int MAX_BATCH_SIZE = 100;

    public function __construct(
        private NodeRepository $nodes,
        private FlexCrmDrivePermissionGuard $guard = new FlexCrmDrivePermissionGuard(),
    ) {}

    #[\NoDiscard]
    public function execute(GetFilesSummaryBatchInput $input, OperationContext $ctx): GetFilesSummaryBatchOutput
    {
        $remainingMs = $ctx->remainingBudgetMs((int) hrtime(true));
        if ($remainingMs < WireDeadlineBudget::RECEIVER_MIN_MS) {
            throw DocumentVaultProblems::fromCode('deadline_exceeded', 504, retryable: true);
        }

        $count = count($input->items);
        if ($count < 1 || $count > self::MAX_BATCH_SIZE) {
            throw DocumentVaultProblems::fromCode('invalid_batch_size', 400);
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw DocumentVaultProblems::fromCode('scope_required', 403);
        $ids = array_map(static fn (FilesSummaryRefDto $item): string => $item->id, $input->items);
        $found = $this->nodes->findManyByIds($ctx->accountId->value, $companyId, $ids);
        $readable = $this->guard->filterReadable($found, $ctx, 'view');

        $byId = [];
        foreach ($readable as $row) {
            $byId[strtolower((string) ($row['id'] ?? $row['node_id']))] = $row;
        }

        $hasFullFilesSlot = ($ctx->hasLicensedAppSlot('addon:storage') || $ctx->hasLicensedAppSlot('app:files')) && ! $input->forceRedactedBadge;
        $summaries = [];

        foreach ($input->items as $item) {
            $row = $byId[strtolower($item->id)] ?? null;
            if ($row === null) {
                continue;
            }

            $redacted = ! $hasFullFilesSlot || (($row['fls_redacted'] ?? false) === true);
            $sdkItem = new EntitySummaryItem(
                ref: EntityRef::of($item->type, $item->id),
                title: $redacted ? 'Protected File' : (string) ($row['name'] ?? 'File'),
                subtitle: $redacted ? null : (isset($row['mime_type']) ? (string) $row['mime_type'] : null),
                statusBadge: $redacted ? null : (isset($row['lifecycle_state']) ? (string) $row['lifecycle_state'] : 'active'),
                updatedAtIso: (string) ($row['updated_at'] ?? '2026-12-04T00:00:00Z'),
                aclVersion: (int) ($row['acl_version'] ?? 1),
                redactedBadge: $redacted,
            );

            $summaries[] = new FilesSummaryItemOutputDto(
                type: $sdkItem->ref->type->value,
                id: $sdkItem->ref->id->value,
                title: $sdkItem->title,
                subtitle: $sdkItem->subtitle,
                statusBadge: $sdkItem->statusBadge,
                updatedAtIso: $sdkItem->updatedAtIso,
                aclVersion: $sdkItem->aclVersion,
                redactedBadge: $sdkItem->redactedBadge,
            );
        }

        return new GetFilesSummaryBatchOutput($summaries);
    }
}

final readonly class GetFilesSummaryBatchInput
{
    /**
     * @param list<FilesSummaryRefDto> $items
     */
    public function __construct(
        public array $items,
        public bool $forceRedactedBadge = false,
    ) {}
}

final readonly class FilesSummaryRefDto
{
    public function __construct(
        public string $type,
        public string $id,
    ) {}
}

final readonly class FilesSummaryItemOutputDto
{
    public function __construct(
        public string $type,
        public string $id,
        public string $title,
        public ?string $subtitle,
        public ?string $statusBadge,
        public string $updatedAtIso,
        public int $aclVersion,
        public bool $redactedBadge,
    ) {}
}

final readonly class GetFilesSummaryBatchOutput
{
    /**
     * @param list<FilesSummaryItemOutputDto> $items
     */
    public function __construct(public array $items) {}
}
