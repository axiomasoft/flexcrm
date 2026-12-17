<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Infrastructure\Repositories;

use FlexChassis\Kernel\Scope\ScopeContext;
use Illuminate\Database\Connection;
use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use FlexCrm\Modules\Organization\Application\Ports\OrgMemberRepository;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgConnectionResolver;
use Illuminate\Database\QueryException;
use LogicException;

final readonly class PgOrgMemberRepository implements OrgMemberRepository
{
    public function __construct(private PgConnectionResolver $connections) {}

    /** Also used by the local workspace's verified worker connection. */
    public static function lockAccount(Connection $db): void
    {
        if ($db->transactionLevel() < 1 || !$db->scalar(<<<'SQL'
            SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(
                'org:member-removal:' || NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), ''), 0))
            AND pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(
                'org:member-removal:' || NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), ''), 6101))
            SQL, [], false)) {
            throw OrganizationProblems::concurrencyConflict();
        }
    }

    public function preview(string $company, string $user, bool $lock = false): array
    {
        $db = $this->connections->connection();
        if ($lock) {
            self::lockAccount($db);
        }
        $member = $db->table('org.company_members as m')
            ->join('org.companies as c', 'c.id', '=', 'm.company_id')
            ->join('org.users as u', 'u.id', '=', 'm.user_id')
            ->where('m.company_id', $company)->where('m.user_id', $user)
            ->whereNull('m.deleted_at')->whereNull('u.deleted_at')->whereNull('c.deleted_at')
            ->where('u.status', 'active')->when($lock, fn ($q) => $q->lock('FOR UPDATE OF m NOWAIT'))
            ->first(['m.id', 'm.joined_at', 'c.quota_freeze_status'])
            ?? throw OrganizationProblems::fromCode('resource_not_found', 404);
        if ($member->quota_freeze_status !== 'active') {
            throw OrganizationProblems::fromCode('company_read_only', 403);
        }
        $departments = $db->table('org.department_members')->where('company_id', $company)
            ->where('user_id', $user)->orderBy('id')->get(['id', 'department_id', 'role', 'is_primary'])->all();
        $heads = $db->table('org.departments')->where('company_id', $company)
            ->where('head_user_id', $user)->whereNull('deleted_at')->orderBy('id')->pluck('id')->all();

        return ['membership' => $member, 'departments' => $departments, 'heads' => $heads];
    }

    public function closeCompany(ScopeContext $scope, string $user, int $epoch, string $operation): array
    {
        $db = $this->connections->connection();
        $db->selectOne("SELECT pg_catalog.set_config('flexcrm.membership_remove_operation', ?, true)", [$operation], false);
        $row = $db->selectOne('SELECT * FROM org.remove_company_member_v1(?,?,?,?,?)', [
            $scope->scopeId, $user, $epoch, $scope->incarnation, $scope->binding->recoveryGeneration,
        ], false);
        if ($row?->membership_closed !== true) {
            throw OrganizationProblems::concurrencyConflict();
        }
        $db->table('org.department_members')->where('company_id', $scope->scopeId)->where('user_id', $user)->delete();

        return (array) $row;
    }

    public function removeMember(string $companyId, string $userId): array
    {
        try {
            $row = $this->connections->connection()->selectOne(
                'SELECT * FROM org.remove_member_v1(?::uuid, ?::uuid)', [$companyId, $userId], false,
            );
        } catch (QueryException $error) {
            throw match ($error->errorInfo[0] ?? null) {
                '55P03' => OrganizationProblems::fromCode('command_in_progress', 409, true),
                '42501' => OrganizationProblems::fromCode('tenant_scope_mismatch', 403),
                'P0002' => OrganizationProblems::fromCode('resource_not_found', 404),
                'P0001' => OrganizationProblems::fromCode('owner_membership_change_forbidden', 403),
                default => $error,
            };
        }
        if ($row === null) {
            throw new LogicException('Member removal returned no receipt.');
        }

        return [
            'removed' => $row->removed === true,
            'revocation_epoch' => (int) $row->revocation_epoch,
            'seat_allocation_ref' => $row->seat_allocation_ref,
        ];
    }

    public function reconcileSeats(?string $limit): array
    {
        try {
            $rows = $this->connections->connection()->select(
                'SELECT * FROM org.reconcile_seats_v1(?::numeric)', [$limit], false,
            );
        } catch (QueryException $error) {
            throw match ($error->errorInfo[0] ?? null) {
                '55P03' => OrganizationProblems::fromCode('command_in_progress', 409, true),
                '42501' => OrganizationProblems::fromCode('tenant_scope_mismatch', 403),
                'P0001' => OrganizationProblems::fromCode('entitlement_snapshot_stale', 503, true),
                default => $error,
            };
        }
        $frozen = 0;
        $affected = [];
        foreach ($rows as $row) {
            $frozen += (int) ($row->new_seat_state === 'frozen_over_quota');
            $affected[] = $row->user_id;
        }

        return ['frozen' => $frozen, 'unfrozen' => count($affected) - $frozen, 'affected_user_ids' => $affected];
    }

    public function exchangeSeats(string $freezeUserId, string $activateUserId): int
    {
        try {
            return (int) $this->connections->connection()->scalar(
                'SELECT org.exchange_quota_seats_v1(?::uuid, ?::uuid)', [$freezeUserId, $activateUserId], false,
            );
        } catch (QueryException $error) {
            throw match ($error->errorInfo[0] ?? null) {
                '55P03' => OrganizationProblems::fromCode('command_in_progress', 409, true),
                '42501' => OrganizationProblems::fromCode('tenant_scope_mismatch', 403),
                'P0001' => OrganizationProblems::fromCode('invalid_seat_exchange', 409),
                default => $error,
            };
        }
    }

    public function findUserLocale(string $userId): ?string
    {
        return $this->connections->connection()->table('org.org_users')->useWritePdo()
            ->where('id', $userId)->whereNull('deleted_at')->value('locale');
    }
}
