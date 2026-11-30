<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Application\Ports;

interface OrgSettingsRepositoryPort
{
    public function upsert(
        string $id,
        string $scopeLevel,
        ?string $companyId,
        ?string $userId,
        string $settingKey,
        mixed $storedValue,
        bool $isSensitive,
        ?string $updatedBy,
    ): void;

    /**
     * @return array{
     *     user: ?array{value: mixed, is_sensitive: bool},
     *     company: ?array{value: mixed, is_sensitive: bool},
     *     account: ?array{value: mixed, is_sensitive: bool}
     * }
     */
    public function findCascadeEntries(string $settingKey, ?string $companyId, ?string $userId): array;
}
