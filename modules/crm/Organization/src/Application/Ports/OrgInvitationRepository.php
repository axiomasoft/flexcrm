<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Ports;

interface OrgInvitationRepository
{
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
     * @return bool True when a new org_users record was created.
     */
    public function finalizeAcceptance(
        string $companyId,
        string $invitationId,
        string $identityId,
        string $allocationRef,
        array $profile,
    ): bool;
}
