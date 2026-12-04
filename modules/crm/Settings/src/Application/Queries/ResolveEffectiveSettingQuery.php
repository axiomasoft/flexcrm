<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Application\Queries;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Settings\Domain\Contracts\DepartmentHierarchyReader;
use FlexCrm\Modules\Settings\Domain\Contracts\EffectiveSettingsCache;
use FlexCrm\Modules\Settings\Domain\Contracts\SettingDefinitionCatalog;
use FlexCrm\Modules\Settings\Domain\Contracts\SettingOverrideRepository;
use FlexCrm\Modules\Settings\Domain\Contracts\SettingSecretCipher;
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
    id: 'settings.values.resolve_effective',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Resolve the effective setting value across the 7-level cascade via Redis epoch cache.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/settings/effective')]
#[ExposeWire(path: '/internal/v1/settings/values/resolve-effective', allowedCallers: ['crm', 'files', 'messenger', 'feed', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'settings_resolve_effective',
    description: 'Resolve the effective value of a setting across the 7-level cascade (secret values are masked).',
    readOnlyHint: true,
)]
#[RequiresPermission('settings.value.view')]
#[RequiresEntitlement(featureKey: 'ai.mcp.enabled', appSlot: 'plan:base')]
final readonly class ResolveEffectiveSettingQuery
{
    private const int DEFAULT_TTL_SECONDS = 300;

    public function __construct(
        private SettingDefinitionCatalog $definitions,
        private SettingOverrideRepository $overrides,
        private EffectiveSettingsCache $cache,
        private DepartmentHierarchyReader $departmentHierarchy,
        private SettingsCascadeResolver $cascadeResolver,
        private ?SettingSecretCipher $secretCipher = null,
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
        private int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
    ) {}

    #[\NoDiscard]
    public function execute(ResolveEffectiveSettingInput $input, OperationContext $ctx): ResolveEffectiveSettingOutput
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

        $cacheKey = $this->buildCacheHash(
            settingKey: $definition->key,
            slots: $ctx->licensedAppSlots,
            companyId: $companyId,
            deptPath: $deptPath,
            roleId: $roleId,
            userId: $userId,
        );

        // Tx0: lock-free Redis lookup `{cfg:<accountId>}:v<epoch>:<hash>` (< 1 ms)
        $cached = $this->cache->get($ctx->accountId->value, $cacheKey);
        if ($cached !== null) {
            $safeValueJson = $definition->secret
                ? json_encode(SettingsCascadeResolver::REDACTED_SECRET, JSON_THROW_ON_ERROR)
                : $cached['value_json'];

            return new ResolveEffectiveSettingOutput(
                settingKey: $cached['setting_key'],
                valueJson: $safeValueJson,
                effectiveLevel: $cached['effective_level'],
                effectiveScopeRef: $cached['effective_scope_ref'],
                locked: $cached['locked'],
                isSecret: $definition->secret,
                fromCache: true,
            );
        }

        // Capture epoch strictly BEFORE querying PostgreSQL so concurrent post-commit epoch bumps drop stale reads.
        $pinnedEpoch = $this->cache->currentEpoch($ctx->accountId->value);

        // Cache miss: load sparse overrides from PG (Tx1 read-only)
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

        $encodedValue = json_encode(
            $definition->secret ? SettingsCascadeResolver::REDACTED_SECRET : $resolved['value'],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );

        // Tx0-post: populate Redis `{cfg:<accountId>}:v<epoch>:<hash>` under the pinned epoch (never storing plaintext secrets)
        $this->cache->put(
            accountId: $ctx->accountId->value,
            cacheKey: $cacheKey,
            setting: [
                'setting_key' => $definition->key,
                'value_json' => $encodedValue,
                'effective_level' => $resolved['effective_level'],
                'effective_scope_ref' => $resolved['effective_scope_ref'],
                'locked' => $resolved['locked'],
                'is_secret' => $definition->secret,
            ],
            ttlSeconds: $this->ttlSeconds,
            epoch: $pinnedEpoch,
        );

        return new ResolveEffectiveSettingOutput(
            settingKey: $definition->key,
            valueJson: $encodedValue,
            effectiveLevel: $resolved['effective_level'],
            effectiveScopeRef: $resolved['effective_scope_ref'],
            locked: $resolved['locked'],
            isSecret: $definition->secret,
            fromCache: false,
        );
    }

    /**
     * Internal trusted in-process entrypoint for host services explicitly authorized to decrypt a secret setting.
     * Never exposed over MCP, REST, or Wire.
     */
    #[\NoDiscard]
    public function resolveTrustedInternal(
        string $settingKey,
        OperationContext $ctx,
        ?string $departmentId = null,
        ?string $deptPath = null,
    ): mixed {
        if ($ctx->channel !== 'in_process') {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'settings.secret_auth_failed',
                detail: 'Trusted secret resolution is restricted to verified in_process execution.',
                context: ['setting_key' => $settingKey],
            );
        }

        $definition = $this->definitions->find($settingKey);
        if ($definition === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'settings.unknown_key',
                detail: sprintf('Unknown setting key "%s".', $settingKey),
                context: ['setting_key' => $settingKey],
            );
        }

        if (! $definition->secret) {
            return $this->execute(
                new ResolveEffectiveSettingInput(settingKey: $settingKey, departmentId: $departmentId, deptPath: $deptPath),
                $ctx,
            )->value();
        }

        if ($this->secretCipher === null) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'settings.secret_auth_failed',
                detail: 'Secret cipher is not configured.',
                context: ['setting_key' => $settingKey],
            );
        }

        $companyId = $ctx->activeCompanyId?->value;
        $resolvedDeptPath = $deptPath;
        if ($resolvedDeptPath === null && $departmentId !== null && $companyId !== null) {
            $resolvedDeptPath = $this->departmentHierarchy->getDeptPath($companyId, $departmentId);
        }
        if ($resolvedDeptPath === null) {
            $resolvedDeptPath = $ctx->orgScopeLtree;
        }

        $records = $this->overrides->findCascadeChain($definition->key, [
            'account_id' => $ctx->accountId->value,
            'plan_app_refs' => $ctx->licensedAppSlots,
            'company_id' => $companyId,
            'dept_path' => $resolvedDeptPath,
            'active_role_id' => $ctx->activeRoleId?->value,
            'user_id' => $ctx->actorUserId->value,
        ]);

        $overrideEntities = array_map(SettingOverride::fromRecord(...), $records);
        $resolved = $this->cascadeResolver->resolve(
            definition: $definition,
            overrides: $overrideEntities,
            targetDeptPath: $resolvedDeptPath,
            maskSecrets: false,
        );

        $winner = $resolved['winning_override'];
        if ($winner === null) {
            return $definition->defaultValue;
        }

        if ($winner->secretCiphertext === null || $winner->secretNonce === null || $winner->secretKeyVersion === null) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'settings.secret_auth_failed',
                detail: 'Encrypted secret payload is missing for secret setting override.',
                context: ['setting_key' => $definition->key],
            );
        }

        $plaintextJson = $this->secretCipher->decrypt(
            payload: [
                'ciphertext' => $winner->secretCiphertext,
                'nonce' => $winner->secretNonce,
                'key_version' => $winner->secretKeyVersion,
            ],
            accountId: $ctx->accountId->value,
            settingKey: $definition->key,
            scopeLevel: strtolower($winner->scopeLevel->name),
            scopeRef: $winner->scopeRef,
        );

        return json_decode($plaintextJson, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<string> $slots
     */
    private function buildCacheHash(
        string $settingKey,
        array $slots,
        ?string $companyId,
        ?string $deptPath,
        ?string $roleId,
        ?string $userId,
    ): string {
        $canonical = $this->jcs->canonicalizeValue([
            'key' => $settingKey,
            'slots' => $slots,
            'company' => $companyId ?? '',
            'dept' => $deptPath ?? '',
            'role' => $roleId ?? '',
            'user' => $userId ?? '',
        ]);

        return hash('sha256', $canonical);
    }
}
