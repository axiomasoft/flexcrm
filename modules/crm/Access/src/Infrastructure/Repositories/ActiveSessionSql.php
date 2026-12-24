<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\Repositories;

/** Shared by snapshot reads, Wire checks and the final mutation fence. Bind the admitted account ID. */
final class ActiveSessionSql
{
    public const string CURRENT = <<<'SQL'
        s.account_id = ? AND r.account_id = s.account_id
        AND s.bound_company_id = s.company_id AND s.user_id = s.principal_id
        AND s.bound_role_revision = r.role_revision AND r.azguard_panel = 'crm'
        AND (r.company_id IS NULL OR r.company_id = s.company_id)
        AND (a.company_id, a.principal_type, a.principal_id, a.role_id)
          = (s.company_id, s.principal_type, s.principal_id, s.active_role_id)
        AND s.invalidated_at IS NULL AND a.revoked_at IS NULL AND r.deleted_at IS NULL AND NOT r.is_archived
        AND (s.expires_at IS NULL OR s.expires_at > pg_catalog.statement_timestamp())
        AND (a.expires_at IS NULL OR a.expires_at > pg_catalog.statement_timestamp())
        SQL;
}
