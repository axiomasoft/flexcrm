<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Application\Quotas;

use DateTimeImmutable;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgConnectionResolver;
use Illuminate\Database\Connection;
use InvalidArgumentException;

final readonly class OverQuotaFreezeApplicator
{
    public function __construct(private OrgTransactionPort $transactions, private PgConnectionResolver $connections) {}

    /**
     * Apply an expired, verified account policy. The caller resolves administrators
     * and the disabled slots' registered module names before entering the tenant transaction.
     *
     * @param list<string> $administratorIds
     * @param list<string> $disabledModules
     * @return array{companies: int, seats: int, modules: int}
     */
    public function apply(
        string $account, int $policyEpoch, DateTimeImmutable $graceUntil, DateTimeImmutable $now,
        ?string $companyLimit, ?string $seatLimit, array $administratorIds, array $disabledModules,
    ): array {
        if ($now < $graceUntil) {
            return ['companies' => 0, 'seats' => 0, 'modules' => 0];
        }
        foreach ([$companyLimit, $seatLimit] as $limit) {
            if ($limit !== null && preg_match('/\A(?:0|[1-9][0-9]{0,37})\z/', $limit) !== 1) {
                throw new InvalidArgumentException('Freeze limits must be exact non-negative integers.');
            }
        }
        foreach ($administratorIds as $id) {
            if (!is_string($id) || preg_match(WireContext::UUID_V7, $id) !== 1) {
                throw new InvalidArgumentException('Invalid administrator identity.');
            }
        }
        foreach ($disabledModules as $module) {
            if (!is_string($module) || preg_match('/\A[a-z0-9_.-]+\/[a-z0-9_.-]+\z/', $module) !== 1 || strlen($module) > 160) {
                throw new InvalidArgumentException('Invalid disabled module name.');
            }
        }

        return $this->transactions->run(function () use ($account, $policyEpoch, $companyLimit, $seatLimit, $administratorIds, $disabledModules): array {
            $scope = $this->transactions->scope();
            $db = $this->connections->connection();
            if ($scope->accountId !== $account || $scope->scopeMode !== ScopeMode::HoldingAll
                || $db->getConfig('username') !== 'crm_core_worker') {
                throw new WireError('tenant_scope_mismatch', 403, 'Freeze requires the verified account worker scope.');
            }
            if (!$this->transactions->acquireAdvisoryXactLock(SeatReconciliationService::lockKey($account))) {
                throw new WireError('command_in_progress', 409, 'Seat reconciliation is already in progress.', true, 1);
            }

            $epoch = $db->table('org.org_entitlement_cache')->useWritePdo()->where('id', 1)
                ->where('account_id', $account)->lock('for share nowait')->first(['policy_epoch']);
            if ($epoch === null || (string) $epoch->policy_epoch !== (string) $policyEpoch || $policyEpoch < 1) {
                throw new WireError('entitlement_snapshot_stale', 503, 'The freeze policy is no longer current.', true);
            }

            return [
                'companies' => $companyLimit === null ? 0 : $this->freezeCompanies($db, $companyLimit),
                'seats' => $seatLimit === null ? 0 : $this->freezeSeats($db, $seatLimit, $administratorIds),
                'modules' => $this->freezeModules($db, $disabledModules),
            ];
        });
    }

    private function freezeCompanies(Connection $db, string $limit): int
    {
        return $db->update(<<<'SQL'
            WITH ranked AS (
                SELECT id, is_primary, row_number() OVER (ORDER BY is_primary DESC, created_at, id) AS priority
                FROM org.org_companies
                WHERE deleted_at IS NULL AND quota_freeze_status = 'active'
            )
            UPDATE org.org_companies AS company
            SET quota_freeze_status = 'read_only_over_quota', quota_frozen_at = pg_catalog.clock_timestamp(),
                updated_at = pg_catalog.clock_timestamp()
            FROM ranked
            WHERE company.id = ranked.id AND company.deleted_at IS NULL AND company.quota_freeze_status = 'active'
                AND NOT company.is_primary AND ranked.priority::numeric > ?::numeric(38,0)
            SQL, [$limit]);
    }

    /** @param list<string> $administrators */
    private function freezeSeats(Connection $db, string $limit, array $administrators): int
    {
        return $db->update(<<<'SQL'
            WITH candidates AS (
                SELECT id, is_company_owner, id = ANY (?::uuid[]) AS is_admin, created_at, last_seen_at
                FROM org.org_users
                WHERE deleted_at IS NULL AND status = 'active' AND seat_state = 'active'
            ), ranked AS (
                SELECT id, row_number() OVER (
                    ORDER BY is_company_owner DESC, is_admin DESC,
                        CASE WHEN is_admin THEN created_at END ASC NULLS LAST,
                        CASE WHEN NOT is_admin THEN last_seen_at END DESC NULLS LAST, id
                ) AS priority
                FROM candidates
            )
            UPDATE org.org_users AS member
            SET seat_state = 'frozen_over_quota', seat_frozen_at = pg_catalog.clock_timestamp(),
                updated_at = pg_catalog.clock_timestamp(), revocation_epoch = revocation_epoch + 1
            FROM ranked
            WHERE member.id = ranked.id AND member.deleted_at IS NULL AND member.status = 'active' AND member.seat_state = 'active'
                AND NOT member.is_company_owner AND ranked.priority::numeric > ?::numeric(38,0)
            SQL, ['{'.implode(',', $administrators).'}', $limit]);
    }

    /** @param list<string> $modules */
    private function freezeModules(Connection $db, array $modules): int
    {
        if ($modules === []) {
            return 0;
        }

        return $db->table('org.mod_modules')->whereIn('name', $modules)->where('state', 'enabled')->update([
            'state' => 'disabled',
            'meta' => $db->raw(<<<'SQL'
                pg_catalog.jsonb_set(
                    pg_catalog.jsonb_set(meta, '{lifecycle_phase}', '"disabled_readonly"'::jsonb),
                    '{archive_read}', 'true'::jsonb
                )
                SQL),
            'updated_at' => $db->raw('pg_catalog.clock_timestamp()'),
        ]);
    }
}
