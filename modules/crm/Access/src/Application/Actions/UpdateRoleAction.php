<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Actions;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Access\Application\Services\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Domain\Contracts\EpochFenceRepository;
use FlexCrm\Modules\Access\Domain\Contracts\RoleRepository;
use FlexCrm\Modules\Access\Domain\Guards\AntiEscalationPolicyGuard;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionCatalog;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class UpdateRoleFlsOverrideItem
{
    public function __construct(
        public string $field,
        public string $mode,
    ) {}
}

final readonly class UpdateRolePermissionItem
{
    /**
     * @param list<UpdateRoleFlsOverrideItem> $flsOverrides
     * @param ?list<string> $allowedStageIds
     */
    public function __construct(
        public string $permissionKey,
        public string $dataScope = 'company',
        public array $flsOverrides = [],
        public ?array $allowedStageIds = null,
    ) {}
}

final readonly class UpdateRoleInput
{
    /**
     * @param list<UpdateRolePermissionItem> $permissionItems
     */
    public function __construct(
        public string $roleId,
        public string $name,
        public array $permissionItems,
        public int $expectedVersion,
        public ?string $requiredAppSlot = null,
    ) {}
}

final readonly class UpdateRoleOutput
{
    public function __construct(
        public string $roleId,
        public string $slug,
        public string $name,
        public int $version,
        public int $permissionCount,
        public int $newCatalogEpoch,
    ) {}
}

#[Operation(
    id: 'access.roles.update',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Update a custom tenant role permissions and FLS policy under anti-escalation and OCC checks.',
)]
#[ExposeRest(method: HttpMethod::PATCH, path: '/api/v1/access/roles/{roleId}')]
#[ExposeMcp(
    name: 'access_update_role',
    description: 'Update permissions, data scopes, or FLS overrides on a custom tenant role.',
    idempotentHint: true,
)]
#[RequiresPermission('access.roles.manage')]
final readonly class UpdateRoleAction
{
    public function __construct(
        private RoleRepository $roles,
        private CompiledPermissionCatalog $catalog,
        private AntiEscalationPolicyGuard $antiEscalation = new AntiEscalationPolicyGuard(),
        private FieldPolicyEnforcer $flsEnforcer = new FieldPolicyEnforcer(),
        private ?EpochFenceRepository $epochFence = null,
    ) {}

    #[\NoDiscard]
    public function execute(UpdateRoleInput $in, OperationContext $ctx): UpdateRoleOutput
    {
        $accountId = $ctx->accountId->value;
        $existing = $this->roles->findById($accountId, $in->roleId);
        if ($existing === null || $existing['is_archived']) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'access.role_not_found',
                detail: sprintf('Role "%s" was not found or is archived.', $in->roleId),
                context: ['role_id' => $in->roleId],
            );
        }

        if ($existing['is_system']) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'access.system_role_immutable',
                detail: sprintf('System archetype role "%s" cannot be directly mutated.', $existing['slug']),
                context: ['role_id' => $existing['id']],
            );
        }

        if ($existing['version'] !== $in->expectedVersion) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'access.role_version_conflict',
                detail: sprintf('Expected role version %d, found %d.', $in->expectedVersion, $existing['version']),
                context: ['expected_version' => $in->expectedVersion, 'actual_version' => $existing['version']],
            );
        }

        $actorRoleId = $ctx->activeRoleId?->value ?? '';
        $actorMatrix = $actorRoleId !== '' ? $this->roles->permissionsForRole($accountId, $actorRoleId) : [];

        $targetMatrix = [];
        $recordsToSave = [];

        foreach ($in->permissionItems as $item) {
            $canonicalKey = $this->catalog->resolveAlias($item->permissionKey);
            $entry = $canonicalKey !== null ? $this->catalog->get($canonicalKey) : null;
            if ($entry === null || !$entry->grantableToCustomRoles) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'access.unknown_or_non_grantable_permission',
                    detail: sprintf('Permission "%s" does not exist or cannot be granted to custom roles.', $item->permissionKey),
                    context: ['permission_key' => $item->permissionKey],
                );
            }

            $flsMap = [];
            foreach ($item->flsOverrides as $override) {
                $flsMap[$override->field] = $override->mode;
            }
            $this->flsEnforcer->assertRolePolicyPreservesSystemFields($flsMap);

            $targetMatrix[$entry->key] = [
                'data_scope' => $item->dataScope,
                'fls_overrides' => $flsMap,
                'allowed_stage_ids' => $item->allowedStageIds,
            ];
            $recordsToSave[] = [
                'account_id' => $accountId,
                'role_id' => $existing['id'],
                'permission_key' => $entry->key,
                'data_scope' => $item->dataScope,
                'fls_overrides' => $flsMap,
                'allowed_stage_ids' => $item->allowedStageIds,
                'abac_caveat' => null,
            ];
        }

        $actorGuardMatrix = [];
        foreach ($actorMatrix as $permKey => $grant) {
            $fls = [];
            foreach ($grant['fls_overrides'] as $f => $m) {
                if (is_string($m)) {
                    $fls[(string) $f] = $m;
                }
            }
            $actorGuardMatrix[$permKey] = [
                'data_scope' => $grant['data_scope'],
                'fls_overrides' => $fls,
                'allowed_stage_ids' => $grant['allowed_stage_ids'],
            ];
        }

        $this->antiEscalation->assertCanMutateRole(
            actorActiveRoleId: $actorRoleId,
            targetRoleId: $existing['id'],
            actorPermissions: $actorGuardMatrix,
            targetPermissions: $targetMatrix,
        );

        $newVersion = $existing['version'] + 1;
        $nowIso = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');
        $this->roles->saveRole([
            'account_id' => $accountId,
            'id' => $existing['id'],
            'slug' => $existing['slug'],
            'name' => trim($in->name) !== '' ? trim($in->name) : $existing['name'],
            'archetype' => $existing['archetype'],
            'required_app_slot' => $in->requiredAppSlot ?? $existing['required_app_slot'],
            'is_system' => false,
            'is_archived' => false,
            'version' => $newVersion,
            'created_at' => $existing['created_at'],
            'updated_at' => $nowIso,
        ]);
        $this->roles->replacePermissions($accountId, $existing['id'], $recordsToSave);

        $newEpoch = $this->epochFence !== null
            ? $this->epochFence->bumpPolicyEpoch($accountId, $this->catalog->catalogSha256)
            : $ctx->policyEpoch + 1;

        return new UpdateRoleOutput(
            roleId: $existing['id'],
            slug: $existing['slug'],
            name: trim($in->name) !== '' ? trim($in->name) : $existing['name'],
            version: $newVersion,
            permissionCount: count($recordsToSave),
            newCatalogEpoch: $newEpoch,
        );
    }
}
