<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Infrastructure\Repositories;

use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use FlexCrm\Modules\Organization\Application\Ports\OverQuotaFreezeRepository;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgConnectionResolver;

final readonly class PgQuotaFreezeRepository implements OverQuotaFreezeRepository
{
    public function __construct(private PgConnectionResolver $connections) {}

    public function assertWorkerRole(): void
    {
        $db = $this->connections->connection();
        if ($db->getConfig('username') !== 'crm_core_worker'
            || $db->scalar("SELECT session_user = 'crm_core_worker' AND current_user = session_user", [], false) !== true) {
            throw OrganizationProblems::fromCode('tenant_scope_mismatch', 403);
        }
    }

    public function lockCurrentPolicyEpoch(string $accountId): ?int
    {
        $row = $this->connections->connection()->table('org.org_entitlement_cache')->useWritePdo()->where('id', 1)
            ->where('account_id', $accountId)->lock('for share nowait')->first(['policy_epoch']);

        return $row === null ? null : (int) $row->policy_epoch;
    }

    public function freezeCompanies(string $limit): int
    {
        $db = $this->connections->connection();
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

    /** @param list<string> $administratorIds */
    public function freezeSeats(string $limit, array $administratorIds): array
    {
        $db = $this->connections->connection();
        $rows = $db->select(<<<'SQL'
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
            RETURNING member.id
            SQL, ['{'.implode(',', $administratorIds).'}', $limit], false);

        return array_map(static fn (object $row): string => $row->id, $rows);
    }

    /** @param list<string> $modules */
    public function freezeModules(array $modules): int
    {
        $db = $this->connections->connection();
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
