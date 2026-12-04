<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Actions;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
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

final readonly class CreateRoleFlsOverrideItem
{
    public function __construct(
        public string $field,
        public string $mode,
    ) {}
}

final readonly class CreateRolePermissionItem
{
    /**
     * @param list<CreateRoleFlsOverrideItem> $flsOverrides
     * @param ?list<string> $allowedStageIds
     */
    public function __construct(
        public string $permissionKey,
        public string $dataScope = 'company',
        public array $flsOverrides = [],
        public ?array $allowedStageIds = null,
    ) {}
}

final readonly class CreateRoleInput
{
    /**
     * @param list<CreateRolePermissionItem> $permissionItems
     */
    public function __construct(
        public string $slug,
        public string $name,
        public array $permissionItems,
        public ?string $requiredAppSlot = null,
    ) {}
}

final readonly class CreateRoleOutput
{
    public function __construct(
        public string $roleId,
        public string $slug,
        public string $name,
        public ?string $requiredAppSlot,
        public int $version,
        public int $permissionCount,
        public int $newCatalogEpoch,
    ) {}
}

#[Operation(
    id: 'access.roles.create',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Create a custom tenant role with AntiEscalationPolicyGuard and FLS mandatory-field checks.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/access/roles', successStatus: 201)]
#[ExposeMcp(
    name: 'access_create_role',
    description: 'Create a custom tenant role with permission scopes and FLS overrides under anti-escalation checks.',
)]
#[RequiresPermission('access.roles.manage')]
final readonly class CreateRoleAction
{
    public function __construct(
        private RoleRepository $roles,
        private CompiledPermissionCatalog $catalog,
        private AntiEscalationPolicyGuard $antiEscalation = new AntiEscalationPolicyGuard(),
        private FieldPolicyEnforcer $flsEnforcer = new FieldPolicyEnforcer(),
        private ?EpochFenceRepository $epochFence = null,
    ) {}

    #[\NoDiscard]
    public function execute(CreateRoleInput $in, OperationContext $ctx): CreateRoleOutput
    {
        $slug = trim($in->slug);
        $name = trim($in->name);
        if ($slug === '' || $name === '') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'access.invalid_role_payload',
                detail: 'Role slug and name must not be empty.',
            );
        }

        $accountId = $ctx->accountId->value;
        if ($this->roles->findBySlug($accountId, $slug) !== null) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'access.role_slug_exists',
                detail: sprintf('A role with slug "%s" already exists in this account.', $slug),
                context: ['slug' => $slug],
            );
        }

        $actorRoleId = $ctx->activeRoleId?->value ?? '';
        $actorMatrix = $actorRoleId !== '' ? $this->roles->permissionsForRole($accountId, $actorRoleId) : [];

        $roleId = UuidV7::generate();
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
                'role_id' => $roleId,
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
            targetRoleId: $roleId,
            actorPermissions: $actorGuardMatrix,
            targetPermissions: $targetMatrix,
        );

        $nowIso = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');
        $this->roles->saveRole([
            'account_id' => $accountId,
            'id' => $roleId,
            'slug' => $slug,
            'name' => $name,
            'archetype' => null,
            'required_app_slot' => $in->requiredAppSlot,
            'is_system' => false,
            'is_archived' => false,
            'version' => 1,
            'created_at' => $nowIso,
            'updated_at' => $nowIso,
        ]);
        $this->roles->replacePermissions($accountId, $roleId, $recordsToSave);

        $newEpoch = $this->epochFence !== null
            ? $this->epochFence->bumpPolicyEpoch($accountId, $this->catalog->catalogSha256)
            : $ctx->policyEpoch + 1;

        return new CreateRoleOutput(
            roleId: $roleId,
            slug: $slug,
            name: $name,
            requiredAppSlot: $in->requiredAppSlot,
            version: 1,
            permissionCount: count($recordsToSave),
            newCatalogEpoch: $newEpoch,
        );
    }
}
