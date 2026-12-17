<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Ports;

interface OrgInvitationRepository
{
    /** @return array{generation:string, slot:array, request:array} */
    public function reserveAddress(string $account, string $company, string $address, ?string $limit, array $request): array;

    public function settleAddress(array $reservation, ?string $invitation, ?string $failure = null): void;

    public function page(string $company, ?string $status, ?string $department, ?array $cursor, int $limit): array;

    public function lockPending(string $company, string $id): array;

    public function startDelivery(string $company, string $id, string $operation, string $handle): void;

    public function delivery(string $company, string $id, string $operation): ?array;

    public function finishDelivery(string $company, string $id, string $operation, string $status): bool;

    public function transition(string $company, string $id, ?string $identity): void;

    public function checkResume(string $invitation, string $identity, ?string $allocation = null): bool;

    public function insertInvitation(
        string $id,
        string $companyId,
        string $deliveryEmail,
        string $tokenHashHex,
        string $targetRoleId,
        ?string $departmentId,
        string $invitedByUserId,
        string $expiresAt,
    ): void;

    /**
     * @return array{status: string, invited_by_user_id: string, issuer_active: ?bool, accepted_by_identity_id: ?string, expires_at: string}|null
     */
    public function findAndLockInvitation(string $companyId, string $invitationId, string $targetRoleId): ?array;

    public function findActiveSeatAllocation(string $identityId): ?string;

    /**
     * Finalizes seat allocation, upserts company membership, and marks the invitation accepted.
     *
     * @param  array{full_name: string, email: string, locale: string, timezone: string, profile_version: int}  $profile
     * @return int|null Account epoch for a new activation or null when the seat was already active.
     */
    public function finalizeAcceptance(
        string $companyId,
        string $invitationId,
        string $identityId,
        string $allocationRef,
        array $profile,
    ): ?int;
}
