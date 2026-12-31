<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Infrastructure\Persistence;

use Closure;
use FlexCMS\Kernel\Database\TenantSqlTransaction;
use FlexCMS\Kernel\Database\TransactionState;
use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCMS\Kernel\Problem\ProblemCategory;
use FlexCMS\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Settings\Application\Actions\SetSettingOverrideAction;
use FlexCrm\Modules\Settings\Domain\Contracts\SettingOverrideRepository;
use FlexCMS\Sdk\Attributes\ExposeWire;
use FlexCMS\Sdk\Settings\SettingsScopeLevel;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;

/**
 * @phpstan-import-type SettingOverrideRecord from SettingOverrideRepository
 * @phpstan-import-type CascadeScope from SettingOverrideRepository
 */
final readonly class PgSettingOverrideRepository implements SettingOverrideRepository
{
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    /**
     * @param ConnectionInterface|(Closure(): ConnectionInterface) $db
     * @param (Closure(): ?ScopeContext)|null $scopeResolver
     * @param (Closure(): ?int)|null $wireRemainingBudgetMsProbe
     */
    public function __construct(
        private ConnectionInterface|Closure $db,
        private ?Closure $scopeResolver = null,
        private ?Closure $wireRemainingBudgetMsProbe = null,
    ) {}

    public function findCascadeChain(string $key, array $scope): array
    {
        $this->assertWireDeadlineBudget();
        $conn = $this->resolveConnection();
        $scopeCtx = $this->scopeResolver !== null ? ($this->scopeResolver)() : null;

        $accountId = $scope['account_id'];
        $companyId = $scope['company_id'] ?? null;
        $deptPath = $scope['dept_path'] ?? null;
        $roleId = $scope['active_role_id'] ?? null;
        $userId = $scope['user_id'] ?? null;
        $planSlotRefs = $scope['plan_app_refs'] ?? [];

        /** @var array<string, string> $slotUuidToRef */
        $slotUuidToRef = [];
        foreach ($planSlotRefs as $slotRef) {
            if ($slotRef === '') {
                continue;
            }
            $slotUuid = preg_match(self::UUID_PATTERN, $slotRef) === 1
                ? strtolower($slotRef)
                : SetSettingOverrideAction::deterministicSlotUuid($slotRef);
            $slotUuidToRef[$slotUuid] = $slotRef;
        }
        $planUuidsPgArray = '{'.implode(',', array_keys($slotUuidToRef)).'}';

        $sql = <<<'SQL'
            SELECT o.id,
                   o.account_id,
                   o.company_id,
                   o.setting_key,
                   o.scope_level,
                   o.scope_ref_id,
                   o.dept_path::text AS dept_path,
                   o.value_json::text AS value_json,
                   o.locked_by_parent,
                   o.version,
                   o.updated_by,
                   pg_catalog.encode(s.ciphertext, 'hex') AS secret_ciphertext_hex,
                   pg_catalog.encode(s.nonce, 'hex') AS secret_nonce_hex,
                   s.key_version AS secret_key_version
              FROM settings.setting_overrides o
              LEFT JOIN settings.encrypted_secret_values s
                ON s.override_id = o.id
             WHERE o.setting_key = ?
               AND (
                   (o.scope_level IN ('global', 'system') AND o.account_id IS NULL)
                   OR (o.scope_level = 'plan_app' AND o.account_id = ?::uuid AND o.scope_ref_id = ANY(?::uuid[]))
                   OR (o.scope_level = 'account' AND o.account_id = ?::uuid AND o.scope_ref_id = ?::uuid)
                   OR (o.scope_level = 'company' AND o.account_id = ?::uuid AND o.company_id = ?::uuid AND o.scope_ref_id = ?::uuid)
                   OR (o.scope_level = 'department' AND o.account_id = ?::uuid AND o.company_id = ?::uuid AND ?::ext.ltree IS NOT NULL AND o.dept_path OPERATOR(ext.@>) ?::ext.ltree)
                   OR (o.scope_level = 'active_role' AND o.account_id = ?::uuid AND o.scope_ref_id = ?::uuid AND o.company_id = ?::uuid)
                   OR (o.scope_level = 'user' AND o.account_id = ?::uuid AND o.scope_ref_id = ?::uuid AND o.company_id = ?::uuid)
               )
             ORDER BY CASE o.scope_level
                          WHEN 'global' THEN 1
                          WHEN 'system' THEN 1
                          WHEN 'plan_app' THEN 2
                          WHEN 'account' THEN 3
                          WHEN 'company' THEN 4
                          WHEN 'department' THEN 5
                          WHEN 'active_role' THEN 6
                          WHEN 'user' THEN 7
                      END ASC,
                      ext.nlevel(o.dept_path) ASC NULLS FIRST,
                      o.id ASC
            SQL;

        $fullBindings = [
            $key,
            $accountId,
            $planUuidsPgArray,
            $accountId,
            $accountId,
            $accountId,
            $companyId,
            $companyId,
            $accountId,
            $companyId,
            $deptPath,
            $deptPath,
            $accountId,
            $roleId,
            $companyId,
            $accountId,
            $userId,
            $companyId,
        ];

        $rows = ($scopeCtx instanceof ScopeContext && ! TransactionState::isOpen($conn))
            ? TenantSqlTransaction::readOnly(
                $conn,
                $scopeCtx,
                static fn (ConnectionInterface $txDb): array => $txDb->select($sql, $fullBindings, false),
            )
            : $conn->select($sql, $fullBindings, false);

        $records = [];
        foreach ($rows as $row) {
            $hydrated = self::hydrateRow($row, $slotUuidToRef);
            if ($hydrated !== null) {
                $records[] = $hydrated;
            }
        }

        return $records;
    }

    public function findExact(
        string $key,
        SettingsScopeLevel $scopeLevel,
        ?string $scopeRefId,
        ?string $deptPath = null,
        ?string $accountId = null,
        ?string $companyId = null,
    ): ?array {
        $this->assertWireDeadlineBudget();
        $conn = $this->resolveConnection();
        $scopeCtx = $this->scopeResolver !== null ? ($this->scopeResolver)() : null;
        $levelStr = self::toStorageScopeLevel($scopeLevel);
        $resolvedAccountId = $accountId ?? ($scopeLevel !== SettingsScopeLevel::GLOBAL ? $scopeCtx?->accountId : null);
        $resolvedCompanyId = $companyId ?? (self::isCompanyBoundScope($scopeLevel) ? $scopeCtx?->scopeId : null);

        $sql = <<<'SQL'
            SELECT o.id,
                   o.account_id,
                   o.company_id,
                   o.setting_key,
                   o.scope_level,
                   o.scope_ref_id,
                   o.dept_path::text AS dept_path,
                   o.value_json::text AS value_json,
                   o.locked_by_parent,
                   o.version,
                   o.updated_by,
                   pg_catalog.encode(s.ciphertext, 'hex') AS secret_ciphertext_hex,
                   pg_catalog.encode(s.nonce, 'hex') AS secret_nonce_hex,
                   s.key_version AS secret_key_version
              FROM settings.setting_overrides o
              LEFT JOIN settings.encrypted_secret_values s
                ON s.override_id = o.id
             WHERE o.account_id IS NOT DISTINCT FROM ?::uuid
               AND o.company_id IS NOT DISTINCT FROM ?::uuid
               AND o.setting_key = ?
               AND o.scope_level = ?
               AND o.scope_ref_id IS NOT DISTINCT FROM ?::uuid
               AND o.dept_path IS NOT DISTINCT FROM ?::ext.ltree
            SQL;

        $bindings = [$resolvedAccountId, $resolvedCompanyId, $key, $levelStr, $scopeRefId, $deptPath];

        $row = ($scopeCtx instanceof ScopeContext && ! TransactionState::isOpen($conn))
            ? TenantSqlTransaction::readOnly(
                $conn,
                $scopeCtx,
                static fn (ConnectionInterface $txDb): mixed => $txDb->selectOne($sql, $bindings, false),
            )
            : $conn->selectOne($sql, $bindings, false);

        return $row === null ? null : self::hydrateRow($row, []);
    }

    public function upsertWithOcc(array $override, ?int $expectedVersion = null): array
    {
        $this->assertWireDeadlineBudget();
        $conn = $this->resolveConnection();
        $scopeCtx = $this->scopeResolver !== null ? ($this->scopeResolver)() : null;

        try {
            if ($scopeCtx instanceof ScopeContext && ! TransactionState::isOpen($conn)) {
                return TenantSqlTransaction::run(
                    $conn,
                    $scopeCtx,
                    static fn (ConnectionInterface $txDb): array => self::executeUpsertWithOcc($txDb, $override, $expectedVersion),
                );
            }

            return self::executeUpsertWithOcc($conn, $override, $expectedVersion);
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '55P03' || (string) $e->getCode() === '23505') {
                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'settings.version_conflict',
                    detail: sprintf('Concurrent update conflict on setting "%s".', $override['setting_key']),
                    context: ['setting_key' => $override['setting_key']],
                    previous: $e,
                );
            }
            throw $e;
        }
    }

    public function deleteWithOcc(
        string $key,
        SettingsScopeLevel $scopeLevel,
        ?string $scopeRefId,
        ?string $deptPath,
        int $expectedVersion,
        ?string $accountId = null,
        ?string $companyId = null,
    ): bool {
        $this->assertWireDeadlineBudget();
        $conn = $this->resolveConnection();
        $scopeCtx = $this->scopeResolver !== null ? ($this->scopeResolver)() : null;
        $resolvedAccountId = $accountId ?? ($scopeLevel !== SettingsScopeLevel::GLOBAL ? $scopeCtx?->accountId : null);
        $resolvedCompanyId = $companyId ?? (self::isCompanyBoundScope($scopeLevel) ? $scopeCtx?->scopeId : null);

        try {
            if ($scopeCtx instanceof ScopeContext && ! TransactionState::isOpen($conn)) {
                return TenantSqlTransaction::run(
                    $conn,
                    $scopeCtx,
                    static fn (ConnectionInterface $txDb): bool => self::executeDeleteWithOcc(
                        $txDb,
                        $key,
                        $scopeLevel,
                        $scopeRefId,
                        $deptPath,
                        $expectedVersion,
                        $resolvedAccountId,
                        $resolvedCompanyId,
                    ),
                );
            }

            return self::executeDeleteWithOcc(
                $conn,
                $key,
                $scopeLevel,
                $scopeRefId,
                $deptPath,
                $expectedVersion,
                $resolvedAccountId,
                $resolvedCompanyId,
            );
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '55P03') {
                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'settings.version_conflict',
                    detail: sprintf('Concurrent lock conflict while resetting setting "%s".', $key),
                    context: ['setting_key' => $key],
                    previous: $e,
                );
            }
            throw $e;
        }
    }

    /**
     * @param SettingOverrideRecord $override
     * @return SettingOverrideRecord
     */
    private static function executeUpsertWithOcc(
        ConnectionInterface $db,
        array $override,
        ?int $expectedVersion,
    ): array {
        $levelStr = self::toStorageScopeLevel($override['scope_level']);
        $encodedValue = json_encode($override['value'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $existing = $db->selectOne(
            <<<'SQL'
            SELECT id, version
              FROM settings.setting_overrides
             WHERE account_id IS NOT DISTINCT FROM ?::uuid
               AND company_id IS NOT DISTINCT FROM ?::uuid
               AND setting_key = ?
               AND scope_level = ?
               AND scope_ref_id IS NOT DISTINCT FROM ?::uuid
               AND dept_path IS NOT DISTINCT FROM ?::ext.ltree
               FOR UPDATE NOWAIT
            SQL,
            [
                $override['account_id'],
                $override['company_id'],
                $override['setting_key'],
                $levelStr,
                $override['scope_ref_id'],
                $override['dept_path'],
            ],
            false,
        );

        if ($existing === null) {
            if ($expectedVersion !== null && $expectedVersion > 0) {
                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'settings.version_conflict',
                    detail: sprintf(
                        'Optimistic concurrency conflict on "%s": expected version %d, but no override exists.',
                        $override['setting_key'],
                        $expectedVersion,
                    ),
                    context: [
                        'setting_key' => $override['setting_key'],
                        'expected_version' => $expectedVersion,
                    ],
                );
            }

            $overrideId = $override['id'];
            $newVersion = 1;

            $db->statement(
                <<<'SQL'
                INSERT INTO settings.setting_overrides (
                    id, account_id, company_id, setting_key, scope_level, scope_ref_id, dept_path,
                    value_json, locked_by_parent, version, updated_by, updated_at
                ) VALUES (
                    ?::uuid, ?::uuid, ?::uuid, ?, ?, ?::uuid, ?::ext.ltree,
                    ?::jsonb, ?, 1, ?::uuid, now()
                )
                SQL,
                [
                    $overrideId,
                    $override['account_id'],
                    $override['company_id'],
                    $override['setting_key'],
                    $levelStr,
                    $override['scope_ref_id'],
                    $override['dept_path'],
                    $encodedValue,
                    $override['locked_by_parent'],
                    $override['updated_by'],
                ],
            );
        } else {
            $existingArr = is_object($existing) ? get_object_vars($existing) : (is_array($existing) ? $existing : []);
            $currentVersion = (int) ($existingArr['version'] ?? 0);
            $overrideId = (string) ($existingArr['id'] ?? $override['id']);

            if ($expectedVersion !== null && $currentVersion !== $expectedVersion) {
                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'settings.version_conflict',
                    detail: sprintf(
                        'Optimistic concurrency conflict on "%s": expected version %d, actual %d.',
                        $override['setting_key'],
                        $expectedVersion,
                        $currentVersion,
                    ),
                    context: [
                        'setting_key' => $override['setting_key'],
                        'expected_version' => $expectedVersion,
                        'actual_version' => $currentVersion,
                    ],
                );
            }

            $newVersion = $currentVersion + 1;
            $affected = $db->update(
                <<<'SQL'
                UPDATE settings.setting_overrides
                   SET value_json = ?::jsonb,
                       locked_by_parent = ?,
                       version = ?,
                       updated_by = ?::uuid,
                       updated_at = now()
                 WHERE id = ?::uuid
                   AND version = ?
                SQL,
                [
                    $encodedValue,
                    $override['locked_by_parent'],
                    $newVersion,
                    $override['updated_by'],
                    $overrideId,
                    $currentVersion,
                ],
            );

            if ($affected !== 1) {
                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'settings.version_conflict',
                    detail: sprintf('Optimistic concurrency conflict while updating "%s".', $override['setting_key']),
                    context: ['setting_key' => $override['setting_key']],
                );
            }
        }

        $ciphertext = $override['secret_ciphertext'] ?? null;
        $nonce = $override['secret_nonce'] ?? null;
        $keyVersion = $override['secret_key_version'] ?? null;

        if ($ciphertext !== null && $nonce !== null && $keyVersion !== null) {
            if ($override['account_id'] === null) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'settings.scope_not_allowed',
                    detail: sprintf('Encrypted secret setting "%s" requires a tenant account_id.', $override['setting_key']),
                    context: ['setting_key' => $override['setting_key']],
                );
            }

            $db->statement(
                <<<'SQL'
                INSERT INTO settings.encrypted_secret_values (
                    override_id, account_id, company_id, setting_key, scope_level,
                    ciphertext, nonce, key_version, updated_at
                ) VALUES (
                    ?::uuid, ?::uuid, ?::uuid, ?, ?,
                    pg_catalog.decode(?, 'hex'), pg_catalog.decode(?, 'hex'), ?, now()
                )
                ON CONFLICT (override_id) DO UPDATE SET
                    ciphertext = EXCLUDED.ciphertext,
                    nonce = EXCLUDED.nonce,
                    key_version = EXCLUDED.key_version,
                    updated_at = now()
                SQL,
                [
                    $overrideId,
                    $override['account_id'],
                    $override['company_id'],
                    $override['setting_key'],
                    $levelStr,
                    bin2hex($ciphertext),
                    bin2hex($nonce),
                    $keyVersion,
                ],
            );
        }

        $saved = $override;
        $saved['id'] = $overrideId;
        $saved['version'] = $newVersion;

        return $saved;
    }

    private static function executeDeleteWithOcc(
        ConnectionInterface $db,
        string $key,
        SettingsScopeLevel $scopeLevel,
        ?string $scopeRefId,
        ?string $deptPath,
        int $expectedVersion,
        ?string $accountId,
        ?string $companyId,
    ): bool {
        $levelStr = self::toStorageScopeLevel($scopeLevel);
        $existing = $db->selectOne(
            <<<'SQL'
            SELECT id, version
              FROM settings.setting_overrides
             WHERE account_id IS NOT DISTINCT FROM ?::uuid
               AND company_id IS NOT DISTINCT FROM ?::uuid
               AND setting_key = ?
               AND scope_level = ?
               AND scope_ref_id IS NOT DISTINCT FROM ?::uuid
               AND dept_path IS NOT DISTINCT FROM ?::ext.ltree
               FOR UPDATE NOWAIT
            SQL,
            [$accountId, $companyId, $key, $levelStr, $scopeRefId, $deptPath],
            false,
        );

        if ($existing === null) {
            return false;
        }

        $existingArr = is_object($existing) ? get_object_vars($existing) : (is_array($existing) ? $existing : []);
        $actualVersion = (int) ($existingArr['version'] ?? 0);
        $overrideId = (string) ($existingArr['id'] ?? '');

        if ($actualVersion !== $expectedVersion) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'settings.version_conflict',
                detail: sprintf(
                    'Optimistic concurrency conflict while resetting "%s": expected version %d, actual %d.',
                    $key,
                    $expectedVersion,
                    $actualVersion,
                ),
                context: [
                    'setting_key' => $key,
                    'expected_version' => $expectedVersion,
                    'actual_version' => $actualVersion,
                ],
            );
        }

        $db->delete(
            'DELETE FROM settings.encrypted_secret_values WHERE override_id = ?::uuid',
            [$overrideId],
        );

        $deleted = $db->delete(
            'DELETE FROM settings.setting_overrides WHERE id = ?::uuid AND version = ?',
            [$overrideId, $expectedVersion],
        );

        return $deleted === 1;
    }

    /**
     * @param array<string, string> $slotUuidToRef
     * @return SettingOverrideRecord|null
     */
    private static function hydrateRow(mixed $row, array $slotUuidToRef): ?array
    {
        $data = is_object($row) ? get_object_vars($row) : (is_array($row) ? $row : null);
        if ($data === null) {
            return null;
        }

        $levelName = (string) ($data['scope_level'] ?? '');
        $scopeLevel = match (strtolower($levelName)) {
            'global', 'system' => SettingsScopeLevel::GLOBAL,
            'plan_app' => SettingsScopeLevel::PLAN_APP,
            'account' => SettingsScopeLevel::ACCOUNT,
            'company' => SettingsScopeLevel::COMPANY,
            'department' => SettingsScopeLevel::DEPARTMENT,
            'active_role' => SettingsScopeLevel::ACTIVE_ROLE,
            'user' => SettingsScopeLevel::USER,
            default => null,
        };

        if ($scopeLevel === null) {
            return null;
        }

        $scopeRefId = isset($data['scope_ref_id']) && is_string($data['scope_ref_id']) && $data['scope_ref_id'] !== ''
            ? strtolower($data['scope_ref_id'])
            : null;
        $deptPath = isset($data['dept_path']) && is_string($data['dept_path']) && $data['dept_path'] !== ''
            ? $data['dept_path']
            : null;

        $scopeRef = $scopeRefId ?? $deptPath ?? strtolower($scopeLevel->name);
        if ($scopeLevel === SettingsScopeLevel::PLAN_APP && $scopeRefId !== null && isset($slotUuidToRef[$scopeRefId])) {
            $scopeRef = $slotUuidToRef[$scopeRefId];
        }

        $rawJson = (string) ($data['value_json'] ?? 'null');
        $decodedValue = json_decode($rawJson, true, 64, JSON_THROW_ON_ERROR);

        $record = [
            'id' => (string) ($data['id'] ?? ''),
            'account_id' => isset($data['account_id']) && is_string($data['account_id']) && $data['account_id'] !== ''
                ? $data['account_id']
                : null,
            'company_id' => isset($data['company_id']) && is_string($data['company_id']) && $data['company_id'] !== ''
                ? $data['company_id']
                : null,
            'setting_key' => (string) ($data['setting_key'] ?? ''),
            'scope_level' => $scopeLevel,
            'scope_ref_id' => $scopeRefId,
            'scope_ref' => $scopeRef,
            'dept_path' => $deptPath,
            'value' => $decodedValue,
            'locked_by_parent' => (bool) ($data['locked_by_parent'] ?? false),
            'version' => (int) ($data['version'] ?? 1),
            'updated_by' => (string) ($data['updated_by'] ?? '00000000-0000-0000-0000-000000000000'),
        ];

        $cipherHex = $data['secret_ciphertext_hex'] ?? null;
        $nonceHex = $data['secret_nonce_hex'] ?? null;
        $keyVer = $data['secret_key_version'] ?? null;

        if (is_string($cipherHex) && $cipherHex !== '' && is_string($nonceHex) && $nonceHex !== '' && $keyVer !== null) {
            $cipherBin = hex2bin($cipherHex);
            $nonceBin = hex2bin($nonceHex);
            if ($cipherBin !== false && $nonceBin !== false) {
                $record['secret_ciphertext'] = $cipherBin;
                $record['secret_nonce'] = $nonceBin;
                $record['secret_key_version'] = (int) $keyVer;
            }
        }

        return $record;
    }

    /**
     * Maps canonical `SettingsScopeLevel::GLOBAL` to the pinned PostgreSQL storage value (`'system'`)
     * required by `chk_setting_overrides_account_presence` and RLS policies in `settings.setting_overrides`.
     */
    private static function toStorageScopeLevel(SettingsScopeLevel $scopeLevel): string
    {
        return $scopeLevel === SettingsScopeLevel::GLOBAL
            ? 'system'
            : strtolower($scopeLevel->name);
    }

    private static function isCompanyBoundScope(SettingsScopeLevel $scopeLevel): bool
    {
        return match ($scopeLevel) {
            SettingsScopeLevel::COMPANY,
            SettingsScopeLevel::DEPARTMENT,
            SettingsScopeLevel::ACTIVE_ROLE,
            SettingsScopeLevel::USER => true,
            default => false,
        };
    }

    private function resolveConnection(): ConnectionInterface
    {
        return $this->db instanceof Closure ? ($this->db)() : $this->db;
    }

    private function assertWireDeadlineBudget(): void
    {
        if ($this->wireRemainingBudgetMsProbe === null) {
            return;
        }

        $remainingMs = ($this->wireRemainingBudgetMsProbe)();
        if ($remainingMs !== null && $remainingMs < ExposeWire::MIN_RECEIVER_BUDGET_MS) {
            throw new DomainProblem(
                category: ProblemCategory::Timeout,
                errorCode: 'settings.deadline_exceeded',
                detail: sprintf(
                    'Wire deadline budget (%dms) is below minimum receiver reserve (%dms).',
                    $remainingMs,
                    ExposeWire::MIN_RECEIVER_BUDGET_MS,
                ),
            );
        }
    }
}
