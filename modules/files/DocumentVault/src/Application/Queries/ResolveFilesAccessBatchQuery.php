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
use FlexCrm\Sdk\Entity\EntityAccessDecision;
use FlexCrm\Sdk\Entity\EntityTypeKey;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;

/**
 * EntityAuthority #1 (`files.entities.resolve_access_batch`) — batched access resolution for 1..100 file/folder entities.
 *
 * Enforces `WireDeadlineBudget >= 201ms` caller / `>= 151ms` receiver (`CF-14`), anti-oracle
 * indistinguishability between `hidden` and `not_found`, and blocks PersonalDrive references from foreign cells.
 */
#[Operation(
    id: 'files.entities.resolve_access_batch',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'Resolve access of 1..100 Files entities (anti-oracle, WireDeadlineBudget >= 201ms/151ms).',
)]
#[ExposeWire(
    path: '/internal/v1/files/entities/resolve-access-batch',
    allowedCallers: ['crm', 'messenger', 'feed', 'ai'],
    mutation: false,
)]
#[RequiresPermission('wire.entities.resolve_access')]
#[RequiresEntitlement(appSlot: 'plan:base')]
final readonly class ResolveFilesAccessBatchQuery
{
    public const int MAX_BATCH_SIZE = 100;

    public function __construct(
        private NodeRepository $nodes,
        private FlexCrmDrivePermissionGuard $guard = new FlexCrmDrivePermissionGuard(),
    ) {}

    #[\NoDiscard]
    public function execute(ResolveFilesAccessBatchInput $input, OperationContext $ctx): ResolveFilesAccessBatchOutput
    {
        $remainingMs = $ctx->remainingBudgetMs((int) hrtime(true));
        if ($remainingMs < WireDeadlineBudget::RECEIVER_MIN_MS) {
            throw DocumentVaultProblems::fromCode(
                'deadline_exceeded',
                504,
                retryable: true,
                detail: sprintf('Remaining receiver deadline budget %dms is below %dms.', $remainingMs, WireDeadlineBudget::RECEIVER_MIN_MS),
            );
        }

        $count = count($input->items);
        if ($count < 1 || $count > self::MAX_BATCH_SIZE) {
            throw DocumentVaultProblems::fromCode(
                'invalid_batch_size',
                400,
                detail: sprintf('EntityAuthority batch size %d must be between 1 and %d.', $count, self::MAX_BATCH_SIZE),
            );
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw DocumentVaultProblems::fromCode('scope_required', 403);
        $ids = array_map(static fn (FilesEntityRefItemDto $item): string => $item->id, $input->items);
        $found = $this->nodes->findManyByIds($ctx->accountId->value, $companyId, $ids);
        $readable = $this->guard->filterReadable($found, $ctx, 'view');

        $byId = [];
        foreach ($readable as $row) {
            $id = strtolower((string) ($row['id'] ?? $row['node_id']));
            $byId[$id] = $row;
        }

        $decisions = [];
        foreach ($input->items as $item) {
            $typeKey = EntityTypeKey::fromString($item->type);
            $uuid = UuidV7::fromString($item->id);
            $row = $byId[strtolower($item->id)] ?? null;

            if ($row === null) {
                $decisions[] = self::fromSdkDecision(EntityAccessDecision::hidden($typeKey, $uuid));
                continue;
            }

            $profile = strtolower((string) ($row['drive_profile'] ?? $row['profile'] ?? 'entity_drive'));
            if (in_array($profile, ['personal', FlexCrmDrivePermissionGuard::PROFILE_PERSONAL], true)
                && $ctx->callerCell !== null
                && $ctx->callerCell !== 'files') {
                $decisions[] = self::fromSdkDecision(EntityAccessDecision::hidden($typeKey, $uuid));
                continue;
            }

            /** @var list<string> $allowedActions */
            $allowedActions = isset($row['allowed_actions']) && is_array($row['allowed_actions'])
                ? array_values(array_map('strval', $row['allowed_actions']))
                : ['view', 'download'];

            $decision = new EntityAccessDecision(
                type: $typeKey,
                id: $uuid,
                visible: true,
                allowedActions: $allowedActions,
                aclVersion: isset($row['acl_version']) ? (int) $row['acl_version'] : 1,
                lifecycleState: isset($row['lifecycle_state']) ? (string) $row['lifecycle_state'] : 'active',
                principalGroupUrn: isset($row['principal_group_urn']) ? (string) $row['principal_group_urn'] : null,
            );
            $decisions[] = self::fromSdkDecision($decision);
        }

        return new ResolveFilesAccessBatchOutput($decisions);
    }

    private static function fromSdkDecision(EntityAccessDecision $decision): FilesEntityAccessDecisionDto
    {
        return new FilesEntityAccessDecisionDto(
            type: $decision->type->value,
            id: $decision->id->value,
            visible: $decision->visible,
            allowedActions: $decision->allowedActions,
            aclVersion: $decision->aclVersion,
            lifecycleState: $decision->lifecycleState,
            principalGroupUrn: $decision->principalGroupUrn,
        );
    }
}

final readonly class ResolveFilesAccessBatchInput
{
    /**
     * @param list<FilesEntityRefItemDto> $items
     */
    public function __construct(
        public array $items,
        public string $purpose = 'drive_bind',
    ) {}
}

final readonly class FilesEntityRefItemDto
{
    public function __construct(
        public string $type,
        public string $id,
        public ?int $minAclVersion = null,
    ) {}
}

final readonly class FilesEntityAccessDecisionDto
{
    /**
     * @param list<string> $allowedActions
     */
    public function __construct(
        public string $type,
        public string $id,
        public bool $visible,
        public array $allowedActions,
        public ?int $aclVersion,
        public ?string $lifecycleState,
        public ?string $principalGroupUrn,
    ) {}
}

final readonly class ResolveFilesAccessBatchOutput
{
    /**
     * @param list<FilesEntityAccessDecisionDto> $results
     */
    public function __construct(public array $results) {}
}
