<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\Repositories;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Access\Domain\Problems\AccessControlProblems;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Jcs\JcsDigest;
use FlexCrm\Modules\Access\Application\Ports\ActiveRoleSessionRepository;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;

final readonly class PgActiveRoleSessionRepository implements ActiveRoleSessionRepository
{
    public function __construct(
        private ScopedDatabasePort $database,
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
    ) {}

    public function assertBoundConnection(string $accountId, string $companyId, string $actorId): object
    {
        $scope = $this->database->scope();
        if ($scope->binding === null || $scope->accountId !== $accountId || $scope->scopeId !== $companyId
            || $scope->actorId !== $actorId || $scope->scopeMode->isSystem()) {
            throw AccessControlProblems::fromCode('tenant_scope_mismatch', 403);
        }

        return $this->database->connection();
    }

    public function acquireUserAccessLock(object $db, string $actorId): bool
    {
        assert($db instanceof Connection);

        return $db->scalar(
            'SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))',
            ['access:user:'.$actorId],
            false,
        ) === true;
    }

    public function assertActiveMember(object $db, string $companyId, string $actorId, bool $write, bool $lock = true): bool
    {
        assert($db instanceof Connection);
        $query = $db->table('org.org_company_members as m')
            ->join('org.org_companies as c', 'c.id', '=', 'm.company_id')
            ->join('org.org_users as u', 'u.id', '=', 'm.user_id')
            ->where('m.company_id', $companyId)->where('m.user_id', $actorId)
            ->whereNull('m.deleted_at')->whereNull('c.deleted_at')->whereNull('u.deleted_at')
            ->where('u.status', 'active')->where('u.seat_state', '<>', 'deactivated');
        if ($write && $lock) {
            $query->lock('FOR SHARE OF m, c, u NOWAIT');
        }
        $row = $query->first(['c.parent_company_id', 'u.seat_state']);
        if ($row === null) {
            throw AccessControlProblems::fromCode('membership_revoked', 403);
        }
        if ($write && $row->seat_state !== 'active') {
            throw AccessControlProblems::fromCode('seat_frozen_over_quota', 403);
        }

        return $row->parent_company_id === null;
    }

    public function findWebSession(object $db, string $sessionKey, string $actorId, string $expectedCompanyId, bool $lock): ?object
    {
        assert($db instanceof Connection);
        $query = $db->table('access.acc_active_role_sessions')->where('session_key', $sessionKey)->where('channel', 'web_session');
        if ($lock) {
            $query->lock('FOR UPDATE NOWAIT');
        }
        $row = $query->selectRaw('*, (expires_at IS NULL OR expires_at > pg_catalog.clock_timestamp()) AS unexpired')->first();
        if ($row !== null && ($row->principal_type !== 'user' || $row->principal_id !== $actorId)) {
            throw AccessControlProblems::fromCode('tenant_scope_mismatch', 403);
        }
        if ($row !== null && $row->company_id !== $expectedCompanyId) {
            throw AccessControlProblems::fromCode('active_role_mismatch', 409);
        }

        return $row;
    }

    public function listAssignableRoles(object $db, string $companyId, string $actorId, bool $lock): array
    {
        assert($db instanceof Connection);
        $query = $db->table('access.acc_user_role_assignments as a')
            ->join('access.acc_roles as r', 'r.id', '=', 'a.role_id')
            ->where('a.company_id', $companyId)->where('a.principal_type', 'user')->where('a.principal_id', $actorId)
            ->whereNull('a.revoked_at')->whereRaw('(a.expires_at IS NULL OR a.expires_at > pg_catalog.clock_timestamp())')
            ->where('r.azguard_panel', 'crm')->whereNull('r.deleted_at')->where('r.is_archived', false)
            ->where(static fn ($q) => $q->whereNull('r.company_id')->orWhere('r.company_id', $companyId))
            ->orderByDesc('a.is_default')->orderBy('a.id');
        if ($lock) {
            $query->lock('FOR SHARE OF a NOWAIT');
        }

        return $query->get(['a.id AS assignment_id', 'a.is_default', 'r.id', 'r.code', 'r.role_revision', 'r.company_id'])->all();
    }

    public function lockCompanyRoleRevision(object $db, string $roleId, string $companyId, int $roleRevision): bool
    {
        assert($db instanceof Connection);

        return $db->table('access.acc_roles')->where('id', $roleId)->where('company_id', $companyId)
            ->where('role_revision', $roleRevision)->whereNull('deleted_at')->where('is_archived', false)
            ->lock('FOR SHARE NOWAIT')->first(['id']) !== null;
    }

    public function fetchPolicyRow(object $db, string $accountId, bool $lock): object
    {
        assert($db instanceof Connection);
        $query = $db->table('org.org_entitlement_cache')->where('id', 1)->where('account_id', $accountId);
        if ($lock) {
            $query->lock('FOR SHARE NOWAIT');
        }

        return $query->first(['payload_jcs', 'ed25519_sig', 'key_id'])
            ?? throw AccessControlProblems::fromCode('entitlement_snapshot_stale', 503, retryable: true);
    }

    public function findSwitchReceipt(object $db, string $companyId, string $accountId, string $actorId, string $receiptKey, string $digest): ?array
    {
        assert($db instanceof Connection);
        $json = $db->table('access.azg_audit_log')->where('type', 'role.switched')->where('panel', 'crm')
            ->where('tenant_id', $accountId)->where('subject_type', 'user')->where('subject_id', $actorId)
            ->whereRaw("payload->>'company_id' = ? AND payload->>'command_key' = ?", [$companyId, $receiptKey])
            ->value('payload');
        if ($json === null) {
            return null;
        }
        $receipt = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (!hash_equals($receipt['input_hash'], $digest)) {
            throw AccessControlProblems::fromCode('idempotency_key_conflict', 409);
        }

        return $receipt['response'];
    }

    public function persistRoleSwitch(
        object $db, string $accountId, string $companyId, string $actorId, string $sessionKey, object $role,
        ?object $oldSession, string $receiptKey, string $digest, int $policyEpoch, string $capabilitiesHash,
    ): array {
        assert($db instanceof Connection);
        $clock = $db->raw('pg_catalog.clock_timestamp()');
        $values = [
            'active_role_id' => $role->id, 'assignment_id' => $role->assignment_id,
            'bound_role_revision' => (int) $role->role_revision, 'switched_at' => $clock,
            'invalidated_at' => null, 'invalidation_reason' => null,
        ];
        $epoch = ($oldSession === null ? 0 : (int) $oldSession->session_epoch) + 1;
        if ($oldSession === null) {
            $db->table('access.acc_active_role_sessions')->insert($values + [
                'account_id' => $accountId, 'session_key' => $sessionKey, 'channel' => 'web_session', 'principal_type' => 'user',
                'principal_id' => $actorId, 'company_id' => $companyId, 'session_epoch' => $epoch,
            ]);
        } else {
            $db->table('access.acc_active_role_sessions')->where('id', $oldSession->id)->update($values + ['session_epoch' => $epoch]);
        }
        $accessEpoch = $db->selectOne(<<<'SQL'
            INSERT INTO access.acc_epoch_fence AS f (principal_type, principal_id, company_id)
            VALUES ('user', ?, ?) ON CONFLICT (principal_type, principal_id, company_id)
            DO UPDATE SET access_epoch = f.access_epoch + 1, updated_at = pg_catalog.clock_timestamp()
            RETURNING access_epoch
            SQL, [$actorId, $companyId], false);
        $payload = [
            'company_id' => $companyId, 'user_id' => $actorId, 'old_role_id' => $oldSession?->active_role_id,
            'new_role_id' => $role->id, 'role_revision' => (int) $role->role_revision,
            'session_epoch' => $epoch, 'access_epoch' => (int) $accessEpoch->access_epoch,
        ];
        $response = [
            'company_id' => $companyId, 'active_role_id' => $role->id, 'role_code' => $role->code,
            'role_revision' => (int) $role->role_revision, 'session_epoch' => $epoch, 'company_mode' => 'scoped',
            'ui_capabilities_hash' => $capabilitiesHash, 'access_epoch' => (int) $accessEpoch->access_epoch, 'policy_epoch' => $policyEpoch,
        ];
        $auditId = (string) Str::ulid();
        $sequence = (int) $db->table('access.azg_audit_log')->insertGetId([
            'event_id' => $auditId, 'correlation_id' => $auditId, 'type' => 'role.switched', 'panel' => 'crm',
            'tenant_key' => 'account:'.$accountId, 'tenant_type' => 'account', 'tenant_id' => $accountId,
            'subject_type' => 'user', 'subject_id' => $actorId, 'actor_type' => 'user', 'actor_id' => $actorId,
            'payload' => json_encode($payload + ['command_key' => $receiptKey, 'input_hash' => $digest, 'response' => $response], JSON_THROW_ON_ERROR),
            'occurred_at' => $clock,
        ]);

        return ['response' => $response, 'payload' => $payload, 'sequence' => $sequence, 'session_epoch' => $epoch];
    }

    public function canonicalSwitchDigest(string $companyId, string $roleId): string
    {
        return JcsDigest::ofCanonical($this->jcs->canonicalize(
            json_encode(['company_id' => $companyId, 'role_id' => $roleId], JSON_THROW_ON_ERROR),
            zeroFloat: true,
        ))->value;
    }
}
