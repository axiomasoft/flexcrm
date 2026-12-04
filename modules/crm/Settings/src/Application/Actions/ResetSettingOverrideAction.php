<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Settings\Application\Services\SettingsWarmupService;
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
use FlexCrm\Sdk\Settings\SettingsScopeLevel;

#[Operation(
    id: 'settings.overrides.reset',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Reset (delete) a scoped setting override with OCC check and invalidate the account cache epoch.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/settings/overrides/reset')]
#[ExposeWire(path: '/internal/v1/settings/overrides/reset', allowedCallers: ['crm', 'ai'])]
#[ExposeMcp(
    name: 'settings_reset_override',
    description: 'Delete a setting override at the specified cascade level and bump the Redis account cache epoch.',
    destructiveHint: true,
)]
#[RequiresPermission('settings.value.manage')]
#[RequiresEntitlement(featureKey: 'ai.mcp_write.enabled', appSlot: 'plan:base')]
final readonly class ResetSettingOverrideAction
{
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    public function __construct(
        private SettingDefinitionCatalog $definitions,
        private SettingOverrideRepository $overrides,
        private DepartmentHierarchyReader $departmentHierarchy,
        private SettingsCascadeResolver $cascadeResolver,
        private SettingsWarmupService $warmupService,
    ) {}

    #[\NoDiscard]
    public function execute(ResetSettingOverrideInput $input, OperationContext $ctx): ResetSettingOverrideOutput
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

        if ($input->expectedVersion < 1) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'settings.version_conflict',
                detail: 'Expected version for reset_override must be >= 1.',
                context: ['setting_key' => $definition->key],
            );
        }

        [$accountId, $companyId, $scopeRefId, $deptPath] = $this->resolveCoordinates($input, $ctx, $definition->key);

        $chainRecords = $this->overrides->findCascadeChain($definition->key, [
            'account_id' => $ctx->accountId->value,
            'plan_app_refs' => $ctx->licensedAppSlots,
            'company_id' => $companyId ?? $ctx->activeCompanyId?->value,
            'dept_path' => $deptPath ?? $ctx->orgScopeLtree,
            'active_role_id' => $input->targetRoleId ?? $ctx->activeRoleId?->value,
            'user_id' => $input->targetUserId ?? $ctx->actorUserId->value,
        ]);

        $existingOverrides = array_map(SettingOverride::fromRecord(...), $chainRecords);
        $this->cascadeResolver->assertOverrideAllowed(
            definition: $definition,
            targetLevel: $input->scopeLevel,
            targetDeptPath: $deptPath,
            existingOverrides: $existingOverrides,
        );

        $deleted = $this->overrides->deleteWithOcc(
            key: $definition->key,
            scopeLevel: $input->scopeLevel,
            scopeRefId: $scopeRefId,
            deptPath: $deptPath,
            expectedVersion: $input->expectedVersion,
            accountId: $accountId,
            companyId: $companyId,
        );

        $newEpoch = $this->warmupService->bumpAccountEpochAfterCommit($ctx->accountId->value);

        return new ResetSettingOverrideOutput(
            settingKey: $definition->key,
            scopeLevel: $input->scopeLevel,
            deleted: $deleted,
            cacheEpoch: $newEpoch,
        );
    }

    /**
     * @return array{0: ?string, 1: ?string, 2: ?string, 3: ?string}
     */
    private function resolveCoordinates(
        ResetSettingOverrideInput $input,
        OperationContext $ctx,
        string $settingKey,
    ): array {
        return match ($input->scopeLevel) {
            SettingsScopeLevel::SYSTEM => [null, null, null, null],
            SettingsScopeLevel::PLAN_APP => (static function () use ($input, $ctx): array {
                $slot = $input->scopeRef ?? ($ctx->licensedAppSlots[0] ?? 'plan:base');
                $refId = preg_match(self::UUID_PATTERN, $slot) === 1
                    ? strtolower($slot)
                    : SetSettingOverrideAction::deterministicSlotUuid($slot);

                return [strtolower($ctx->accountId->value), null, $refId, null];
            })(),
            SettingsScopeLevel::ACCOUNT => [strtolower($ctx->accountId->value), null, strtolower($ctx->accountId->value), null],
            SettingsScopeLevel::COMPANY => (static function () use ($ctx, $settingKey): array {
                if ($ctx->activeCompanyId === null) {
                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'settings.scope_not_allowed',
                        detail: sprintf('Company scope requires activeCompanyId for setting "%s".', $settingKey),
                        context: ['setting_key' => $settingKey],
                    );
                }
                $companyId = strtolower($ctx->activeCompanyId->value);

                return [strtolower($ctx->accountId->value), $companyId, $companyId, null];
            })(),
            SettingsScopeLevel::DEPARTMENT => (function () use ($input, $ctx, $settingKey): array {
                if ($ctx->activeCompanyId === null) {
                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'settings.scope_not_allowed',
                        detail: sprintf('Department scope requires activeCompanyId for setting "%s".', $settingKey),
                        context: ['setting_key' => $settingKey],
                    );
                }
                $companyId = strtolower($ctx->activeCompanyId->value);
                $deptId = $input->departmentId ?? $input->scopeRef;
                $path = $input->deptPath;
                if ($path === null && $deptId !== null && preg_match(self::UUID_PATTERN, $deptId) === 1) {
                    $path = $this->departmentHierarchy->getDeptPath($companyId, $deptId);
                }
                if ($path === null || $path === '') {
                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'settings.scope_not_allowed',
                        detail: sprintf('Department ltree path could not be resolved for setting "%s".', $settingKey),
                        context: ['setting_key' => $settingKey],
                    );
                }
                $refId = ($deptId !== null && preg_match(self::UUID_PATTERN, $deptId) === 1)
                    ? strtolower($deptId)
                    : SetSettingOverrideAction::deterministicSlotUuid('dept:'.$companyId.':'.$path);

                return [strtolower($ctx->accountId->value), $companyId, $refId, $path];
            })(),
            SettingsScopeLevel::ACTIVE_ROLE => (static function () use ($input, $ctx, $settingKey): array {
                $companyId = $ctx->activeCompanyId !== null ? strtolower($ctx->activeCompanyId->value) : null;
                $roleId = $input->targetRoleId ?? $input->scopeRef ?? $ctx->activeRoleId?->value;
                if ($companyId === null || $roleId === null || preg_match(self::UUID_PATTERN, $roleId) !== 1) {
                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'settings.scope_not_allowed',
                        detail: sprintf('ActiveRole scope requires activeCompanyId and roleId for setting "%s".', $settingKey),
                        context: ['setting_key' => $settingKey],
                    );
                }

                return [strtolower($ctx->accountId->value), $companyId, strtolower($roleId), null];
            })(),
            SettingsScopeLevel::USER => (static function () use ($input, $ctx, $settingKey): array {
                $companyId = $ctx->activeCompanyId !== null ? strtolower($ctx->activeCompanyId->value) : null;
                $userId = $input->targetUserId ?? $input->scopeRef ?? $ctx->actorUserId->value;
                if ($companyId === null || preg_match(self::UUID_PATTERN, $userId) !== 1) {
                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'settings.scope_not_allowed',
                        detail: sprintf('User scope requires activeCompanyId and userId for setting "%s".', $settingKey),
                        context: ['setting_key' => $settingKey],
                    );
                }

                return [strtolower($ctx->accountId->value), $companyId, strtolower($userId), null];
            })(),
        };
    }
}
