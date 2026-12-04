<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Settings\Domain\Contracts\DepartmentHierarchyReader;
use FlexCrm\Modules\Settings\Domain\Contracts\SettingDefinitionCatalog;
use FlexCrm\Modules\Settings\Domain\Contracts\SettingOverrideRepository;
use FlexCrm\Modules\Settings\Domain\Entities\SettingOverride;
use FlexCrm\Modules\Settings\Domain\Services\SettingsCascadeResolver;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'settings.values.explain_cascade',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Explain all 7 cascade levels, department ltree nodes, parent locks, and discarded lower overrides.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/settings/explain')]
#[ExposeWire(path: '/internal/v1/settings/values/explain-cascade', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'settings_explain_cascade',
    description: 'Explain all 7 levels of the settings cascade with department ltree inheritance and parent lock status.',
    readOnlyHint: true,
)]
#[RequiresPermission('settings.value.explain')]
#[RequiresEntitlement(featureKey: 'ai.mcp.enabled', appSlot: 'plan:base')]
final readonly class ExplainSettingsCascadeQuery
{
    public function __construct(
        private SettingDefinitionCatalog $definitions,
        private SettingOverrideRepository $overrides,
        private DepartmentHierarchyReader $departmentHierarchy,
        private SettingsCascadeResolver $cascadeResolver,
    ) {}

    #[\NoDiscard]
    public function execute(ExplainSettingsCascadeInput $input, OperationContext $ctx): ExplainSettingsCascadeOutput
    {
        $definition = $this->definitions->find($input->settingKey);
        if ($definition === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'settings.unknown_key',
                detail: sprintf('Unknown setting key "%s".', $input->settingKey),
                context: ['setting_key' => $input->settingKey],
            );
        }

        $companyId = $ctx->activeCompanyId?->value;
        $deptPath = $input->deptPath;
        if ($deptPath === null && $input->departmentId !== null && $companyId !== null) {
            $deptPath = $this->departmentHierarchy->getDeptPath($companyId, $input->departmentId);
        }
        if ($deptPath === null) {
            $deptPath = $ctx->orgScopeLtree;
        }

        $roleId = $input->targetRoleId ?? $ctx->activeRoleId?->value;
        $userId = $input->targetUserId ?? $ctx->actorUserId->value;

        $records = $this->overrides->findCascadeChain($definition->key, [
            'account_id' => $ctx->accountId->value,
            'plan_app_refs' => $ctx->licensedAppSlots,
            'company_id' => $companyId,
            'dept_path' => $deptPath,
            'active_role_id' => $roleId,
            'user_id' => $userId,
        ]);

        $overrideEntities = array_map(SettingOverride::fromRecord(...), $records);
        $resolved = $this->cascadeResolver->resolve(
            definition: $definition,
            overrides: $overrideEntities,
            targetDeptPath: $deptPath,
            maskSecrets: true,
        );

        return ExplainSettingsCascadeOutput::fromSteps(
            settingKey: $definition->key,
            effectiveValue: $definition->secret ? SettingsCascadeResolver::REDACTED_SECRET : $resolved['value'],
            effectiveLevel: $resolved['effective_level'],
            effectiveScopeRef: $resolved['effective_scope_ref'],
            locked: $resolved['locked'],
            lockedByLevel: $resolved['locked_by_level'],
            isSecret: $definition->secret,
            resolutionSteps: $resolved['steps'],
        );
    }
}
