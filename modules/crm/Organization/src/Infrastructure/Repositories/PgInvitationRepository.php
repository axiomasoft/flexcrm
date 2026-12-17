<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Infrastructure\Repositories;

use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\StateMachine\StateMachine;
use FlexChassis\Kernel\StateMachine\TransitionGraph;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Organization\Application\Ports\OrgInvitationRepository;
use FlexCrm\Modules\Organization\Application\Ports\CustodyEffectStore;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgConnectionResolver;
use Illuminate\Database\QueryException;
use FlexCrm\Modules\Organization\Contracts\MemberAuthority;
use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;

final readonly class PgInvitationRepository implements OrgInvitationRepository
{
    public function __construct(
        private PgConnectionResolver $connections,
        private StateMachineSqlGuard $guard,
        private MemberAuthority $authority,
        private CustodyEffectStore $effects,
    ) {}

    private const string STATE = "CASE WHEN status = 'pending' AND expires_at <= statement_timestamp() THEN 'expired' ELSE status END";

    public function reserveAddress(string $account, string $company, string $address, ?string $limit, array $request): array
    {
        $db = $this->connections->connection();
        PgOrgMemberRepository::lockAccount($db);
        try {
            $generation = $db->scalar('SELECT org.assert_invitation_issue_ready_v1(?, ?)', [$company, $address], false);
        } catch (QueryException $error) {
            if (($error->errorInfo[0] ?? null) === '55P03') {
                throw OrganizationProblems::fromCode('command_in_progress', 409, true);
            }
            throw $error;
        }
        $history = $db->table('org.invitations')->where('company_id', $company)
            ->whereRaw('lower(btrim(delivery_email)) = ?', [$address]);
        if ((clone $history)->where('status', 'pending')->whereRaw('expires_at > statement_timestamp()')->exists()) {
            throw OrganizationProblems::fromCode('invitation_already_pending', 409);
        }
        if ($limit !== null && $db->scalar(<<<'SQL'
            SELECT count(*) >= ?::numeric AND NOT COALESCE(bool_or(email_normalized = ?), false)
            FROM org.users WHERE status = 'active' AND seat_state = 'active' AND deleted_at IS NULL
            SQL, [$limit, $address], false)) {
            throw OrganizationProblems::fromCode('quota_exceeded', 402);
        }
        // A terminal invitation starts another address generation. The original issue
        // remains reserved across process death or lost replies, even with a different K.
        $last = $history->orderByDesc('created_at')->orderByDesc('id')->value('id');

        $key = hash('sha256', $company."\0".$address."\0".$last."\0".$generation);
        // Only a verified permanent denial opens a new slot. Keep every unknown outcome
        // bound to its original actor and input, including a retry from the local staff flow.
        do {
            $slot = $this->effects->prepareOperation($account, $company, 'org.invitation.address', $key, ['generation' => $generation]);
            $key = $slot['operation_id'];
        } while ($slot['status'] === 'failed');
        $binding = $this->effects->prepareOperation($account, $company, 'org.invitation.request', $key, $request);

        return ['generation' => $generation, 'slot' => $slot, 'request' => $binding];
    }

    public function settleAddress(array $reservation, ?string $invitation, ?string $failure = null): void
    {
        $data = $invitation === null ? null : ['invitation' => $invitation, 'generation' => $reservation['generation']];
        foreach ([$reservation['slot'], $reservation['request']] as $effect) {
            if (!$this->effects->finalizeCas($effect['id'], $effect['scope_id'], 'pending', $effect['operation_id'],
                $failure === null ? 'completed' : 'failed', data: $data, error: $failure)) {
                throw OrganizationProblems::concurrencyConflict();
            }
        }
    }

    public function page(string $company, ?string $status, ?string $department, ?array $cursor, int $limit): array
    {
        $query = $this->connections->connection()->table('org.invitations')->where('company_id', $company)
            ->select(['id', 'company_id', 'delivery_email', 'department_id', 'intended_role_id as target_role_id',
                'created_at', 'expires_at', 'accepted_by_identity_id', 'delivery_status'])->selectRaw(self::STATE.' AS status');
        if ($status !== null) {
            $query->whereRaw(self::STATE.' = ?', [$status]);
        }
        if ($department !== null) {
            $query->where('department_id', $department);
        }
        $back = $cursor[2] ?? false;
        if ($cursor !== null) {
            $query->whereRaw('(created_at, id) '.($back ? '>' : '<').' (?::timestamptz, ?::uuid)', [$cursor[0], $cursor[1]]);
        }
        $order = $back ? 'asc' : 'desc';

        return $query->orderBy('created_at', $order)->orderBy('id', $order)->limit($limit + 1)
            ->get()->map(static fn (object $row): array => (array) $row)->all();
    }

    public function lockPending(string $company, string $id): array
    {
        $row = $this->connections->connection()->table('org.invitations')->where('company_id', $company)
            ->where('id', $id)->select(['id', 'company_id', 'expires_at', 'delivery_handle', 'delivery_status'])->selectRaw(self::STATE.' AS status')
            ->lock('FOR UPDATE NOWAIT')->first() ?? throw OrganizationProblems::nodeNotFound();
        if ($row->status !== 'pending') {
            throw OrganizationProblems::fromCode('invitation_not_pending', 409);
        }

        return (array) $row;
    }

    public function startDelivery(string $company, string $id, string $operation, string $handle): void
    {
        $changed = $this->connections->connection()->table('org.invitations')->where('company_id', $company)
            ->where('id', $id)->where('status', 'pending')->whereRaw('expires_at > clock_timestamp()')
            ->update(['delivery_operation_id' => $operation, 'delivery_handle' => $handle, 'delivery_status' => 'unconfirmed']);
        if ($changed !== 1) {
            throw OrganizationProblems::concurrencyConflict();
        }
    }

    public function delivery(string $company, string $id, string $operation): ?array
    {
        $row = $this->connections->connection()->table('org.invitations')->where('company_id', $company)->where('id', $id)
            ->where('delivery_operation_id', $operation)->where('status', 'pending')->whereRaw('expires_at > clock_timestamp()')
            ->lock('FOR UPDATE NOWAIT')->first(['id', 'delivery_email', 'expires_at', 'delivery_status', 'delivery_handle']);

        return $row === null ? null : (array) $row;
    }

    public function finishDelivery(string $company, string $id, string $operation, string $status): bool
    {
        return $this->connections->connection()->table('org.invitations')->where('company_id', $company)
            ->where('id', $id)->where('delivery_operation_id', $operation)->where('status', 'pending')
            ->where('delivery_status', 'unconfirmed')->whereRaw('expires_at > clock_timestamp()')
            ->update(['delivery_status' => $status]) === 1;
    }

    public function checkResume(string $invitation, string $identity, ?string $allocation = null): bool
    {
        return $this->connections->connection()->scalar('SELECT org.resume_invitation_member_v1(?,?,?)',
            [$invitation, $identity, $allocation], false);
    }

    public function transition(string $company, string $id, ?string $identity): void
    {
        $db = $this->connections->connection();
        $query = $db->table('org.org_invitations')->where('company_id', $company)->where('id', $id);
        $invitation = (clone $query)->lock('FOR UPDATE NOWAIT')->sole(['id', 'status']);
        $machine = new StateMachine(TransitionGraph::fromArray(['pending' => ['accepted', 'revoked']]), $this->guard,
            ['org.org_invitations'], $db, gucName: 'flexcrm.fsm_guard_token');
        $changes = $identity === null ? ['status' => 'revoked'] : [
            'status' => 'accepted', 'accepted_by_identity_id' => $identity, 'accepted_at' => $db->raw('clock_timestamp()'),
        ];
        $count = $machine->fire($invitation, $changes['status'], static fn (): int => $query->where('status', 'pending')
            ->whereRaw('expires_at > clock_timestamp()')->update($changes));
        if ($count !== 1) {
            throw new WireError('invalid_invitation', 404, 'The invitation is unavailable.');
        }
    }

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
        PgOrgMemberRepository::lockAccount($db);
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
    ): ?int {
        $db = $this->connections->connection();
        try {
            $resumed = $this->checkResume($invitationId, $identityId, $allocationRef);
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
        $invite = $db->table('org.invitations')->where('company_id', $companyId)
            ->where('id', $invitationId)->sole(['department_id', 'intended_role_id']);
        if ($invite->department_id !== null) {
            $db->table('org.department_members')->insertOrIgnore([
                'company_id' => $companyId, 'user_id' => $identityId, 'department_id' => $invite->department_id, 'role' => 'member',
            ]);
        }
        $this->authority->grant($companyId, $identityId, $invite->intended_role_id, $invite->department_id, $invitationId);
        $this->transition($companyId, $invitationId, $identityId);

        return $created === true || $resumed
            ? (int) $db->table('org.users')->where('id', $identityId)->sole(['revocation_epoch'])->revocation_epoch
            : null;
    }
}
