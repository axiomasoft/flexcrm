<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Domain\Contracts;

/**
 * Domain persistence contract for DocumentVault nodes, folders, CoW pointers, grants, and holds (`CF-04`).
 */
interface NodeRepository
{
    /**
     * @return ?array<string, mixed>
     */
    #[\NoDiscard]
    public function findById(string $accountId, string $companyId, string $nodeId): ?array;

    /**
     * @param list<string> $nodeIds
     * @return list<array<string, mixed>>
     */
    #[\NoDiscard]
    public function findManyByIds(string $accountId, string $companyId, array $nodeIds): array;

    /**
     * @return array{items: list<array<string, mixed>>, next_cursor: ?string}
     */
    #[\NoDiscard]
    public function listChildren(
        string $accountId,
        string $companyId,
        string $driveId,
        ?string $folderId,
        ?string $afterId,
        int $limit,
    ): array;

    /**
     * @return array{items: list<array<string, mixed>>, next_cursor: ?string}
     */
    #[\NoDiscard]
    public function search(
        string $accountId,
        string $companyId,
        ?string $driveId,
        string $query,
        ?string $afterId,
        int $limit,
    ): array;

    /**
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function createFolder(
        string $accountId,
        string $companyId,
        string $driveId,
        ?string $parentId,
        string $name,
        string $createdByUserId,
        ?string $nodeId = null,
    ): array;

    /**
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function copyCowNode(
        string $accountId,
        string $companyId,
        string $sourceNodeId,
        string $targetDriveId,
        ?string $targetParentId,
        string $actorUserId,
        ?string $newName = null,
        ?string $idempotencyKey = null,
        ?string $jcsDigest = null,
    ): array;

    /**
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function moveNode(
        string $accountId,
        string $companyId,
        string $nodeId,
        string $targetDriveId,
        ?string $targetParentId,
        ?string $newName = null,
    ): array;

    /**
     * @param list<string> $pointerIds
     * @return list<string> Detached pointer IDs
     */
    #[\NoDiscard]
    public function detachPointers(
        string $accountId,
        string $companyId,
        string $ownerCell,
        string $ownerEntityId,
        array $pointerIds,
    ): array;

    /**
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function updateGrant(
        string $accountId,
        string $companyId,
        string $nodeId,
        string $subjectKind,
        string $subjectId,
        string $grantRole,
        ?string $externalShareTtlIso = null,
    ): array;

    #[\NoDiscard]
    public function hasActiveLegalHold(string $accountId, string $companyId, string $nodeId): bool;

    /**
     * @param list<string> $nodeIds
     * @return array<string, array{exists: bool, legal_hold_active: bool}>
     */
    #[\NoDiscard]
    public function checkExistsBatch(string $accountId, string $companyId, array $nodeIds): array;
}
