<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Infrastructure\Repositories;

use FlexChassis\Wire\WireError;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgInvitationRepositoryPort;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgConnectionResolver;
use Illuminate\Database\QueryException;

final readonly class PgInvitationRepository implements OrgInvitationRepositoryPort
{
    public function __construct(private PgConnectionResolver $connections) {}

    public function insertInvitation(
        string $id,
        string $companyId,
        string $deliveryEmail,
        string $tokenHashHex,
        string $targetRoleId,
        ?string $departmentId,
        string $invitedByUserId,
        string $expiresAt,
    ): void {
        $db = $this->connections->connection();
        $db->insert(
            "INSERT INTO org.org_invitations (id, company_id, delivery_email, token_hash, intended_role_id,
                department_id, invited_by_user_id, expires_at)
                VALUES (?, ?, ?, pg_catalog.decode(?, 'hex'), ?, ?, ?, ?)",
            [$id, $companyId, $deliveryEmail, $tokenHashHex, $targetRoleId, $departmentId, $invitedByUserId, $expiresAt],
        );
    }

    public function findAndLockInvitation(string $companyId, string $invitationId, string $targetRoleId): ?array
    {
        $row = $this->connections->connection()->table('org.org_invitations')
            ->where(['id' => $invitationId, 'company_id' => $companyId, 'intended_role_id' => $targetRoleId])
            ->lockForUpdate()->first(['status', 'accepted_by_identity_id', 'expires_at']);

        return $row === null ? null : (array) $row;
    }

    public function findActiveSeatAllocation(string $identityId): ?string
    {
        return $this->connections->connection()->table('org.org_users')->useWritePdo()
            ->where('id', $identityId)->where('status', 'active')->where('seat_state', 'active')
            ->whereNull('deleted_at')->value('seat_allocation_ref');
    }

    public function finalizeAcceptance(
        string $companyId,
        string $invitationId,
        string $identityId,
        string $allocationRef,
        array $profile,
    ): bool {
        $db = $this->connections->connection();
        try {
            $created = $db->scalar(
                'SELECT org.finalize_invitation_seat_v1(?::uuid, ?::uuid, ?::uuid, ?, ?, ?, ?, ?::bigint)',
                [$invitationId, $identityId, $allocationRef, $profile['full_name'],
                    $profile['email'], $profile['locale'], $profile['timezone'], $profile['profile_version']],
                useReadPdo: false,
            );
        } catch (QueryException $error) {
            if (($error->errorInfo[0] ?? null) === 'P0001') {
                $message = $error->errorInfo[2] ?? '';
                if (str_contains($message, 'membership_revoked')) {
                    throw new WireError('membership_revoked', 403, 'The identity is inactive in the tenant.');
                }
                if (str_contains($message, 'seat_already_allocated')) {
                    throw new WireError('seat_already_allocated', 409, 'The identity already holds a different seat.');
                }
            }
            if (($error->errorInfo[0] ?? null) === '55P03') {
                throw new WireError('command_in_progress', 409, 'The membership is being updated.', true, 1);
            }
            throw $error;
        }
        $db->table('org.org_company_members')->upsert(['company_id' => $companyId, 'user_id' => $identityId, 'deleted_at' => null],
            ['company_id', 'user_id'], ['deleted_at']);
        $db->table('org.org_invitations')->where('company_id', $companyId)->where('id', $invitationId)
            ->update(['status' => 'accepted', 'accepted_by_identity_id' => $identityId, 'accepted_at' => $db->raw('pg_catalog.clock_timestamp()')]);

        return $created === true;
    }
}
