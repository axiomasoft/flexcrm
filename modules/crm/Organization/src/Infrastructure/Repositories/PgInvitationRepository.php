<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Infrastructure\Repositories;

use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\StateMachine\StateMachine;
use FlexChassis\Kernel\StateMachine\TransitionGraph;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Organization\Application\Ports\OrgInvitationRepository;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgConnectionResolver;
use Illuminate\Database\QueryException;

final readonly class PgInvitationRepository implements OrgInvitationRepository
{
    public function __construct(private PgConnectionResolver $connections, private StateMachineSqlGuard $guard) {}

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
        $db = $this->connections->connection();
        $row = $db->table('org.org_invitations')
            ->where(['id' => $invitationId, 'company_id' => $companyId, 'intended_role_id' => $targetRoleId])
            ->lock('for update nowait')->first(['status', 'invited_by_user_id', 'accepted_by_identity_id', 'expires_at']);
        if ($row === null) {
            return null;
        }
        $issuer = $db->selectOne(<<<'SQL'
            SELECT m.deleted_at IS NULL AND u.deleted_at IS NULL AND u.status = 'active'
               AND u.seat_state <> 'deactivated' AS active
              FROM org.org_company_members m JOIN org.org_users u ON u.id = m.user_id
             WHERE m.company_id = ? AND m.user_id = ?
            FOR SHARE OF m, u NOWAIT
            SQL, [$companyId, $row->invited_by_user_id], false);

        return (array) $row + ['issuer_active' => $issuer?->active];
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
        $query = $db->table('org.org_invitations')->where('company_id', $companyId)->where('id', $invitationId);
        $invitation = (clone $query)->useWritePdo()->sole(['id', 'status']);
        $machine = new StateMachine(TransitionGraph::fromArray(['pending' => ['accepted']]), $this->guard,
            ['org.org_invitations'], $db, gucName: 'flexcrm.fsm_guard_token');
        $count = $machine->fire($invitation, 'accepted', static fn (): int => $query->where('status', 'pending')
            ->update(['status' => 'accepted', 'accepted_by_identity_id' => $identityId, 'accepted_at' => $db->raw('pg_catalog.clock_timestamp()')]));
        if ($count !== 1) {
            throw new WireError('invalid_invitation', 404, 'The invitation is unavailable.');
        }

        return $created === true;
    }
}
