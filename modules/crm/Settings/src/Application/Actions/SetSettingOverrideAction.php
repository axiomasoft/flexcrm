<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Application\Actions;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\DuplicateJsonKeyException;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Json\StreamingJsonLexer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\FieldViolation;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Settings\Application\Services\SettingsWarmupService;
use FlexCrm\Modules\Settings\Domain\Contracts\DepartmentHierarchyReader;
use FlexCrm\Modules\Settings\Domain\Contracts\SettingDefinitionCatalog;
use FlexCrm\Modules\Settings\Domain\Contracts\SettingOverrideRepository;
use FlexCrm\Modules\Settings\Domain\Contracts\SettingSecretCipher;
use FlexCrm\Modules\Settings\Domain\Entities\SettingOverride;
use FlexCrm\Modules\Settings\Domain\Services\JsonSchemaValueValidator;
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
use JsonException;

#[Operation(
    id: 'settings.overrides.set',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Create or update a setting override with JSON Schema 2020-12 validation, PAE secret encryption, and OCC.',
)]
#[ExposeRest(method: HttpMethod::PUT, path: '/api/v1/settings/overrides')]
#[ExposeWire(path: '/internal/v1/settings/overrides/set', allowedCallers: ['crm', 'ai'])]
#[ExposeMcp(
    name: 'settings_set_override',
    description: 'Create or update a scoped setting override with parent lock enforcement and schema validation.',
    idempotentHint: true,
)]
#[RequiresPermission('settings.value.manage')]
#[RequiresEntitlement(featureKey: 'ai.mcp_write.enabled', appSlot: 'plan:base')]
final readonly class SetSettingOverrideAction
{
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    private const string LTREE_PATTERN = '/\A[A-Za-z0-9_]{1,256}(\.[A-Za-z0-9_]{1,256})*\z/';

    public function __construct(
        private SettingDefinitionCatalog $definitions,
        private SettingOverrideRepository $overrides,
        private SettingSecretCipher $secretCipher,
        private DepartmentHierarchyReader $departmentHierarchy,
        private SettingsCascadeResolver $cascadeResolver,
        private JsonSchemaValueValidator $schemaValidator,
        private SettingsWarmupService $warmupService,
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
    ) {}

    #[\NoDiscard]
    public function execute(SetSettingOverrideInput $input, OperationContext $ctx): SetSettingOverrideOutput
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

        $decodedValue = $this->decodeValueJson($definition->key, $input->valueJson);

        [$accountId, $companyId, $scopeRefId, $scopeRef, $deptPath] = $this->resolveScopeCoordinates($input, $ctx, $definition->key);

        // Enforce scope range first so out-of-range scopes report `settings.scope_not_allowed`
        if (
            $input->scopeLevel->value < $definition->minEditableLevel->value
            || $input->scopeLevel->value > $definition->maxOverrideLevel->value
            || ($definition->secret && $input->scopeLevel === SettingsScopeLevel::SYSTEM)
        ) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'settings.scope_not_allowed',
                detail: sprintf(
                    'Setting "%s" cannot be overridden at scope "%s".',
                    $definition->key,
                    strtolower($input->scopeLevel->name),
                ),
                context: [
                    'setting_key' => $definition->key,
                    'requested_scope' => strtolower($input->scopeLevel->name),
                ],
            );
        }

        // Validate value against Draft 2020-12 JSON Schema
        $this->schemaValidator->validate($definition, $decodedValue);

        // Fetch existing cascade chain (Tx1 read) and enforce parent locks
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

        $persistedValue = $decodedValue;
        $secretCiphertext = null;
        $secretNonce = null;
        $secretKeyVersion = null;

        if ($definition->secret) {
            $canonicalPlaintext = $this->jcs->canonicalizeValue($decodedValue);
            $encrypted = $this->secretCipher->encrypt(
                plaintextJson: $canonicalPlaintext,
                accountId: $ctx->accountId->value,
                settingKey: $definition->key,
                scopeLevel: strtolower($input->scopeLevel->name),
                scopeRef: $scopeRef,
            );
            $secretCiphertext = $encrypted['ciphertext'];
            $secretNonce = $encrypted['nonce'];
            $secretKeyVersion = $encrypted['key_version'];
            $persistedValue = [
                '__secret' => true,
                'key_version' => $secretKeyVersion,
            ];
        }

        $overrideEntity = new SettingOverride(
            id: UuidV7::generate(),
            companyId: $companyId,
            settingKey: $definition->key,
            scopeLevel: $input->scopeLevel,
            scopeRefId: $scopeRefId,
            deptPath: $deptPath,
            valueJson: $persistedValue,
            lockedByParent: $input->lockedByParent,
            version: ($input->expectedVersion ?? 0) + 1,
            scopeRef: $scopeRef,
            accountId: $accountId,
            updatedBy: $ctx->actorUserId->value,
            secretCiphertext: $secretCiphertext,
            secretNonce: $secretNonce,
            secretKeyVersion: $secretKeyVersion,
        );

        $saved = $this->overrides->upsertWithOcc($overrideEntity->toRecord(), $input->expectedVersion);

        // Tx0-post (strictly outside DB transaction per S04): defer Redis account epoch bump until after COMMIT
        $newEpoch = $this->warmupService->bumpAccountEpochAfterCommit($ctx->accountId->value);

        return new SetSettingOverrideOutput(
            overrideId: $saved['id'],
            settingKey: $saved['setting_key'],
            scopeLevel: $saved['scope_level'],
            scopeRef: $saved['scope_ref'],
            deptPath: $saved['dept_path'],
            lockedByParent: $saved['locked_by_parent'],
            version: $saved['version'],
            isSecret: $definition->secret,
            cacheEpoch: $newEpoch,
        );
    }

    private function decodeValueJson(string $settingKey, string $rawJson): mixed
    {
        if (trim($rawJson) === '') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'settings.schema_validation_failed',
                detail: sprintf('Value JSON for setting "%s" must not be empty.', $settingKey),
                context: ['setting_key' => $settingKey],
                violations: [new FieldViolation('/valueJson', 'invalid_json', 'Empty JSON string.')],
            );
        }

        try {
            if (function_exists('mb_convert_encoding')) {
                StreamingJsonLexer::scan($rawJson);
            }

            return json_decode($rawJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (DuplicateJsonKeyException $e) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'settings.schema_validation_failed',
                detail: sprintf('Duplicate JSON key rejected for setting "%s" (RFC 8785 S02).', $settingKey),
                context: ['setting_key' => $settingKey],
                violations: [new FieldViolation('/valueJson', 'duplicate_key', 'Duplicate object key in JSON payload.')],
                previous: $e,
            );
        } catch (JsonException $e) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'settings.schema_validation_failed',
                detail: sprintf('Malformed JSON payload for setting "%s".', $settingKey),
                context: ['setting_key' => $settingKey],
                violations: [new FieldViolation('/valueJson', 'invalid_json', 'Malformed JSON syntax.')],
                previous: $e,
            );
        }
    }

    /**
     * @return array{0: ?string, 1: ?string, 2: ?string, 3: string, 4: ?string}
     */
    private function resolveScopeCoordinates(
        SetSettingOverrideInput $input,
        OperationContext $ctx,
        string $settingKey,
    ): array {
        return match ($input->scopeLevel) {
            SettingsScopeLevel::SYSTEM => [null, null, null, 'system', null],
            SettingsScopeLevel::PLAN_APP => (function () use ($input, $ctx): array {
                $slot = $input->scopeRef ?? ($ctx->licensedAppSlots[0] ?? 'plan:base');
                $refUuid = preg_match(self::UUID_PATTERN, $slot) === 1 ? strtolower($slot) : self::deterministicSlotUuid($slot);

                return [strtolower($ctx->accountId->value), null, $refUuid, $slot, null];
            })(),
            SettingsScopeLevel::ACCOUNT => [
                strtolower($ctx->accountId->value),
                null,
                strtolower($ctx->accountId->value),
                strtolower($ctx->accountId->value),
                null,
            ],
            SettingsScopeLevel::COMPANY => (function () use ($ctx, $settingKey): array {
                $companyId = strtolower($this->requireActiveCompany($ctx, $settingKey, 'company'));

                return [strtolower($ctx->accountId->value), $companyId, $companyId, $companyId, null];
            })(),
            SettingsScopeLevel::DEPARTMENT => (function () use ($input, $ctx, $settingKey): array {
                $companyId = strtolower($this->requireActiveCompany($ctx, $settingKey, 'department'));
                $deptId = $input->departmentId ?? $input->scopeRef;
                $resolvedPath = $input->deptPath;

                if ($resolvedPath === null && $deptId !== null && preg_match(self::UUID_PATTERN, $deptId) === 1) {
                    $resolvedPath = $this->departmentHierarchy->getDeptPath($companyId, $deptId);
                }

                if ($resolvedPath === null || preg_match(self::LTREE_PATTERN, $resolvedPath) !== 1) {
                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'settings.scope_not_allowed',
                        detail: sprintf('Department ltree path could not be resolved for setting "%s".', $settingKey),
                        context: [
                            'setting_key' => $settingKey,
                            'requested_scope' => 'department',
                        ],
                    );
                }

                $scopeUuid = ($deptId !== null && preg_match(self::UUID_PATTERN, $deptId) === 1)
                    ? strtolower($deptId)
                    : self::deterministicSlotUuid('dept:'.$companyId.':'.$resolvedPath);

                return [strtolower($ctx->accountId->value), $companyId, $scopeUuid, $scopeUuid, $resolvedPath];
            })(),
            SettingsScopeLevel::ACTIVE_ROLE => (function () use ($input, $ctx, $settingKey): array {
                $companyId = strtolower($this->requireActiveCompany($ctx, $settingKey, 'active_role'));
                $roleId = $input->targetRoleId ?? $input->scopeRef ?? $ctx->activeRoleId?->value;
                if ($roleId === null || preg_match(self::UUID_PATTERN, $roleId) !== 1) {
                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'settings.scope_not_allowed',
                        detail: sprintf('ActiveRole override for "%s" requires a valid role UUID.', $settingKey),
                        context: ['setting_key' => $settingKey, 'requested_scope' => 'active_role'],
                    );
                }
                $normalizedRoleId = strtolower($roleId);

                return [strtolower($ctx->accountId->value), $companyId, $normalizedRoleId, $normalizedRoleId, null];
            })(),
            SettingsScopeLevel::USER => (function () use ($input, $ctx, $settingKey): array {
                $companyId = strtolower($this->requireActiveCompany($ctx, $settingKey, 'user'));
                $userId = $input->targetUserId ?? $input->scopeRef ?? $ctx->actorUserId->value;
                if (preg_match(self::UUID_PATTERN, $userId) !== 1) {
                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'settings.scope_not_allowed',
                        detail: sprintf('User override for "%s" requires a valid user UUID.', $settingKey),
                        context: ['setting_key' => $settingKey, 'requested_scope' => 'user'],
                    );
                }
                $normalizedUserId = strtolower($userId);

                return [strtolower($ctx->accountId->value), $companyId, $normalizedUserId, $normalizedUserId, null];
            })(),
        };
    }

    private function requireActiveCompany(OperationContext $ctx, string $settingKey, string $scopeName): string
    {
        if ($ctx->activeCompanyId === null) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'settings.scope_not_allowed',
                detail: sprintf('Scope "%s" requires an active company context for setting "%s".', $scopeName, $settingKey),
                context: [
                    'setting_key' => $settingKey,
                    'requested_scope' => $scopeName,
                ],
            );
        }

        return $ctx->activeCompanyId->value;
    }

    public static function deterministicSlotUuid(string $token): string
    {
        $namespaceBytes = hex2bin('6ba7b8129dad11d180b400c04fd430c8');
        $hash = sha1(($namespaceBytes !== false ? $namespaceBytes : '').$token, true);
        $bytes = substr($hash, 0, 16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x50);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);
        $hex = bin2hex($bytes);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12),
        );
    }
}
