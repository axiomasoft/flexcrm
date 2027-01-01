<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Domain\Contracts;

use FlexCrm\Sdk\Settings\SettingsScopeLevel;

/**
 * @phpstan-type SettingOverrideRecord array{
 *     id: string,
 *     account_id: ?string,
 *     company_id: ?string,
 *     setting_key: string,
 *     scope_level: SettingsScopeLevel,
 *     scope_ref_id: ?string,
 *     scope_ref: string,
 *     dept_path: ?string,
 *     value: mixed,
 *     locked_by_parent: bool,
 *     version: int,
 *     updated_by: string,
 *     secret_ciphertext?: ?string,
 *     secret_nonce?: ?string,
 *     secret_key_version?: ?int
 * }
 * @phpstan-type CascadeScope array{
 *     account_id: string,
 *     plan_app_refs?: list<string>,
 *     company_id?: ?string,
 *     dept_path?: ?string,
 *     active_role_id?: ?string,
 *     user_id?: ?string
 * }
 */
interface SettingOverrideRepository
{
    /**
     * @param CascadeScope $scope
     * @return list<SettingOverrideRecord>
     */
    public function findCascadeChain(string $key, array $scope): array;

    /**
     * @return SettingOverrideRecord|null
     */
    public function findExact(
        string $key,
        SettingsScopeLevel $scopeLevel,
        ?string $scopeRefId,
        ?string $deptPath = null,
        ?string $accountId = null,
        ?string $companyId = null,
    ): ?array;

    /**
     * @param SettingOverrideRecord $override
     * @return SettingOverrideRecord
     */
    public function upsertWithOcc(array $override, ?int $expectedVersion = null): array;

    public function deleteWithOcc(
        string $key,
        SettingsScopeLevel $scopeLevel,
        ?string $scopeRefId,
        ?string $deptPath,
        int $expectedVersion,
        ?string $accountId = null,
        ?string $companyId = null,
    ): bool;
}
