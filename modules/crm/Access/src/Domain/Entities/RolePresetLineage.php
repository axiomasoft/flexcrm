<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Domain\Entities;

/**
 * Tracks preset synchronization lineage and tenant-customized permission keys
 * for Three-Way Diff preset upgrades (`access.acc_role_preset_lineage`).
 */
final readonly class RolePresetLineage
{
    /**
     * @param list<string> $customizedKeys
     */
    public function __construct(
        public string $accountId,
        public string $roleId,
        public string $presetKey,
        public string $lastSyncedHash,
        public array $customizedKeys = [],
        public string $syncedAt = '',
    ) {}

    public function isCustomized(string $permissionKey): bool
    {
        return in_array($permissionKey, $this->customizedKeys, true);
    }

    /**
     * @param list<string>|null $customizedKeys
     */
    public function withSync(string $newHash, ?array $customizedKeys = null, ?string $syncedAt = null): self
    {
        return new self(
            accountId: $this->accountId,
            roleId: $this->roleId,
            presetKey: $this->presetKey,
            lastSyncedHash: $newHash,
            customizedKeys: $customizedKeys ?? $this->customizedKeys,
            syncedAt: $syncedAt ?? $this->syncedAt,
        );
    }

    /**
     * @param array{
     *     account_id: string,
     *     role_id: string,
     *     preset_key: string,
     *     last_synced_hash: string,
     *     customized_keys: list<string>,
     *     synced_at: string
     * } $record
     */
    public static function fromRecord(array $record): self
    {
        return new self(
            accountId: $record['account_id'],
            roleId: $record['role_id'],
            presetKey: $record['preset_key'],
            lastSyncedHash: $record['last_synced_hash'],
            customizedKeys: $record['customized_keys'],
            syncedAt: $record['synced_at'],
        );
    }

    /**
     * @return array{
     *     account_id: string,
     *     role_id: string,
     *     preset_key: string,
     *     last_synced_hash: string,
     *     customized_keys: list<string>,
     *     synced_at: string
     * }
     */
    public function toRecord(): array
    {
        return [
            'account_id' => $this->accountId,
            'role_id' => $this->roleId,
            'preset_key' => $this->presetKey,
            'last_synced_hash' => $this->lastSyncedHash,
            'customized_keys' => $this->customizedKeys,
            'synced_at' => $this->syncedAt,
        ];
    }
}
