<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Domain\Contracts;

/**
 * Domain persistence contract for TUS 1.0.0 upload sessions and blob pointer bindings (`CF-04`).
 */
interface UploadSessionRepository
{
    /**
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function createSession(
        string $accountId,
        string $companyId,
        string $driveId,
        ?string $parentId,
        string $name,
        int $byteSize,
        string $mimeType,
        ?string $expectedSha256,
        string $callerService,
        string $clientUploadKey,
        string $actorUserId,
        int $chunkSizeBytes = 4_194_304,
        ?string $jcsDigest = null,
        int $ttlSeconds = 7_200,
    ): array;

    /**
     * @return ?array<string, mixed>
     */
    #[\NoDiscard]
    public function findByToken(string $accountId, string $companyId, string $uploadToken): ?array;

    /**
     * @return ?array<string, mixed>
     */
    #[\NoDiscard]
    public function findById(string $accountId, string $companyId, string $uploadId): ?array;

    public function advanceOffset(
        string $accountId,
        string $companyId,
        string $uploadId,
        int $expectedOffset,
        int $nextOffset,
        ?string $hashState = null,
        ?string $dekWrappedB64 = null,
        ?string $partStorageKey = null,
    ): void;

    /**
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function markScanCompleted(
        string $accountId,
        string $companyId,
        string $uploadId,
        string $scanStatus,
        string $sha256Plain,
        string $blobId,
        string $storageKey,
        ?string $dekWrappedB64 = null,
        ?string $keyId = null,
        ?string $cryptoIdentity = null,
    ): array;

    /**
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function bindPointer(
        string $accountId,
        string $companyId,
        string $uploadId,
        string $nodeId,
        string $revisionId,
        string $ownerCell,
        string $ownerEntityType,
        string $ownerEntityId,
        ?string $expectedSha256 = null,
        ?string $idempotencyKey = null,
        ?string $jcsDigest = null,
    ): array;
}
