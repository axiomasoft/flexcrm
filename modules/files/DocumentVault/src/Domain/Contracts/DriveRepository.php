<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Domain\Contracts;

/**
 * Domain persistence contract for DocumentVault entity drives and lifecycle transitions (`CF-04`).
 */
interface DriveRepository
{
    /**
     * @return ?array<string, mixed>
     */
    #[\NoDiscard]
    public function findById(string $accountId, string $companyId, string $driveId): ?array;

    /**
     * @return ?array<string, mixed>
     */
    #[\NoDiscard]
    public function findByEntity(string $accountId, string $companyId, string $entityType, string $entityId): ?array;

    /**
     * Idempotent provisioning (`ON CONFLICT DO NOTHING / DO UPDATE`) for all 4 DriveProfiles.
     *
     * @param list<string> $seedFolders
     * @param list<string> $principalUrns
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function ensureEntityDrive(
        string $accountId,
        string $companyId,
        string $profileCode,
        string $entityType,
        string $entityId,
        string $deterministicDriveId,
        string $rootFolderId,
        array $seedFolders = [],
        array $principalUrns = [],
        int $aclSeq = 1,
    ): array;

    public function markFrozenOnOffboard(string $accountId, string $companyId, string $userId): void;

    public function archiveEntityDrive(string $accountId, string $companyId, string $entityType, string $entityId): void;

    public function transferEntityCompany(
        string $accountId,
        string $fromCompanyId,
        string $toCompanyId,
        string $entityType,
        string $entityId,
    ): void;
}
