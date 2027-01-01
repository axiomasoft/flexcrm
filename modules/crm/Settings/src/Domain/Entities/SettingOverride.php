<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Domain\Entities;

use FlexCrm\Modules\Settings\Domain\Contracts\SettingOverrideRepository;
use FlexCrm\Sdk\Settings\SettingsScopeLevel;
use InvalidArgumentException;

/**
 * @phpstan-import-type SettingOverrideRecord from SettingOverrideRepository
 */
final readonly class SettingOverride
{
    public string $scopeRef;

    public function __construct(
        public string $id,
        public ?string $companyId,
        public string $settingKey,
        public SettingsScopeLevel $scopeLevel,
        public ?string $scopeRefId,
        public ?string $deptPath,
        public mixed $valueJson,
        public bool $lockedByParent = false,
        public int $version = 1,
        ?string $scopeRef = null,
        public ?string $accountId = null,
        public string $updatedBy = '00000000-0000-0000-0000-000000000000',
        public ?string $secretCiphertext = null,
        public ?string $secretNonce = null,
        public ?int $secretKeyVersion = null,
    ) {
        if ($this->id === '') {
            throw new InvalidArgumentException('SettingOverride id must not be empty.');
        }

        if ($this->settingKey === '') {
            throw new InvalidArgumentException('SettingOverride settingKey must not be empty.');
        }

        if ($this->version < 1) {
            throw new InvalidArgumentException('SettingOverride version must be >= 1.');
        }

        if ($this->scopeLevel === SettingsScopeLevel::DEPARTMENT && ($this->deptPath === null || $this->deptPath === '')) {
            throw new InvalidArgumentException('Department SettingOverride requires a non-empty ltree deptPath.');
        }

        $resolvedRef = $scopeRef ?? $this->scopeRefId ?? $this->deptPath ?? strtolower($this->scopeLevel->name);
        $this->scopeRef = $resolvedRef === '' ? strtolower($this->scopeLevel->name) : $resolvedRef;
    }

    /**
     * @param SettingOverrideRecord $record
     */
    #[\NoDiscard]
    public static function fromRecord(array $record): self
    {
        return new self(
            id: $record['id'],
            companyId: $record['company_id'],
            settingKey: $record['setting_key'],
            scopeLevel: $record['scope_level'],
            scopeRefId: $record['scope_ref_id'],
            deptPath: $record['dept_path'],
            valueJson: $record['value'],
            lockedByParent: $record['locked_by_parent'],
            version: $record['version'],
            scopeRef: $record['scope_ref'],
            accountId: $record['account_id'],
            updatedBy: $record['updated_by'],
            secretCiphertext: $record['secret_ciphertext'] ?? null,
            secretNonce: $record['secret_nonce'] ?? null,
            secretKeyVersion: $record['secret_key_version'] ?? null,
        );
    }

    /**
     * @return SettingOverrideRecord
     */
    #[\NoDiscard]
    public function toRecord(): array
    {
        $record = [
            'id' => $this->id,
            'account_id' => $this->accountId,
            'company_id' => $this->companyId,
            'setting_key' => $this->settingKey,
            'scope_level' => $this->scopeLevel,
            'scope_ref_id' => $this->scopeRefId,
            'scope_ref' => $this->scopeRef,
            'dept_path' => $this->deptPath,
            'value' => $this->valueJson,
            'locked_by_parent' => $this->lockedByParent,
            'version' => $this->version,
            'updated_by' => $this->updatedBy,
        ];

        if ($this->secretCiphertext !== null) {
            $record['secret_ciphertext'] = $this->secretCiphertext;
        }
        if ($this->secretNonce !== null) {
            $record['secret_nonce'] = $this->secretNonce;
        }
        if ($this->secretKeyVersion !== null) {
            $record['secret_key_version'] = $this->secretKeyVersion;
        }

        return $record;
    }
}
