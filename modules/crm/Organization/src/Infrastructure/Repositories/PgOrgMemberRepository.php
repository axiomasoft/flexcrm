<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Infrastructure\Repositories;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use FlexCrm\Modules\Organization\Application\Ports\OrgMemberRepository;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgConnectionResolver;
use Illuminate\Database\QueryException;
use LogicException;

final readonly class PgOrgMemberRepository implements OrgMemberRepository
{
    public function __construct(private PgConnectionResolver $connections) {}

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
