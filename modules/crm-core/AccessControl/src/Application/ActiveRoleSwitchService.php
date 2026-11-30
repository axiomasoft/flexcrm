<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Application;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Jcs\JcsDigest;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\UuidGeneratorPort;
use FlexCrm\Modules\OrgStructure\Infrastructure\Entitlements\Ed25519SnapshotVerifier;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use stdClass;

final readonly class ActiveRoleSwitchService
{
    public const array CONSUMERS = ['comms-social', 'office-files', 'ai-gateway'];

    public function __construct(
        private ScopedDatabasePort $database,
        private OrgTransactionPort $transactions,
        private UuidGeneratorPort $ids,
        private Ed25519SnapshotVerifier $verifier,
        private OutboxWriter $outbox = new OutboxWriter(rejectFloats: true),
    ) {}

    public function inspect(string $account, string $company, string $actor, string $sessionKey): array
    {
        if ($this->database->isActive()) {
            throw new WireError('transaction_scope_violation', 503, 'Role resolution requires transaction level zero.');
        }

        return $this->database->run(function () use ($account, $company, $actor, $sessionKey): array {
            $db = $this->boundConnection($account, $company, $actor);
            $this->member($db, $company, $actor, false);
            $session = $this->session($db, $sessionKey, $actor, false);
            $roles = $this->roles($db, $company, $actor, false);

            return ['session' => $session, 'roles' => $roles, 'state' => self::selection($session, $roles)];
        });
    }

    /**
     * An existing invalidated binding is retained until an explicit selection, even when a
     * default is available. Multiple assignments to the same role count as one selection.
     */
    public static function selection(?object $session, array $roles): array
    {
        if ($session !== null) {
            $live = $session->invalidated_at === null && $session->unexpired;
            foreach ($roles as $role) {
                if ($live && $role->assignment_id === $session->assignment_id) {
                    return ['role_inactive' => false, 'initial_role' => null];
                }
            }

            return ['role_inactive' => true, 'initial_role' => null];
        }

        $distinct = [];
        foreach ($roles as $role) {
            if ($role->is_default) {
                return ['role_inactive' => false, 'initial_role' => $role->id];
            }
            $distinct[$role->id] = true;
        }
        if ($distinct === []) {
            throw new WireError('no_active_role_in_company', 403, 'No active role is available in this company.');
        }
        if (count($distinct) > 1) {
            throw new WireError('active_role_selection_required', 409, 'Select an active role in this company.');
        }

        return ['role_inactive' => false, 'initial_role' => array_key_first($distinct)];
    }

    public function switch(
        string $account, string $company, string $actor, string $sessionKey, string $roleId, string $key,
        ?string $traceparent, bool $initial = false, ?string $expectedRole = null,
    ): array {
        if ($this->database->isActive()) {
            throw new WireError('transaction_scope_violation', 503, 'Role switching requires transaction level zero.');
        }
        $digest = JcsDigest::ofCanonical((new JcsCanonicalizer())->canonicalize(json_encode([
            'company_id' => $company, 'role_id' => $roleId,
        ], JSON_THROW_ON_ERROR), zeroFloat: true))->value;
        $receiptKey = hash('sha256', $sessionKey.':'.$key);
        [$snapshot, $root] = $this->database->run(function () use ($account, $company, $actor, $roleId): array {
            $db = $this->boundConnection($account, $company, $actor);
            $root = $this->member($db, $company, $actor, true, false);
            $this->target($this->roles($db, $company, $actor, false), $roleId);
            return [$this->policyRow($db, $account, false), $root];
        });
        // Key material is read before the write transaction opens.
        $policy = $this->verifier->verify($account, $snapshot->payload_jcs, $snapshot->ed25519_sig, $snapshot->key_id);
        self::assertFresh($policy);
        self::assertHolding($root, $policy);

        return $this->database->run(function () use (
            $company, $actor, $sessionKey, $roleId, $receiptKey, $digest, $snapshot, $account, $policy, $traceparent, $initial, $expectedRole,
        ): array {
            $db = $this->boundConnection($account, $company, $actor);
            if (!$this->transactions->acquireAdvisoryXactLock('access:user:'.$actor)) {
                throw new WireError('command_in_progress', 409, 'An access change is in progress.', true);
            }
            $root = $this->member($db, $company, $actor, true);
            if (get_object_vars($this->policyRow($db, $account, true)) !== get_object_vars($snapshot)) {
                throw new WireError('authorization_changed', 409, 'The entitlement policy changed.', true);
            }
            self::assertFresh($policy);
            self::assertHolding($root, $policy);
            $old = $this->session($db, $sessionKey, $actor, true);
            $roles = $this->roles($db, $company, $actor, true);
            $role = $this->target($roles, $roleId);
            if ($role->company_id !== null && $db->table('access.acc_roles')->where('id', $roleId)->where('company_id', $company)
                ->where('role_revision', $role->role_revision)->whereNull('deleted_at')->where('is_archived', false)
                ->lock('FOR SHARE NOWAIT')->first(['id']) === null) {
                throw new WireError('role_inactive', 403, 'The requested role is unavailable.');
            }
            if ($old !== null && !$old->unexpired) {
                throw new WireError('role_inactive', 403, 'The authenticated role session has expired.');
            }
            $receipt = $this->receipt($db, $company, $account, $actor, $receiptKey, $digest);
            if ($receipt !== null) {
                return $receipt;
            }
            if (($expectedRole !== null && $expectedRole !== $old?->active_role_id)
                || ($initial && self::selection($old, $roles)['initial_role'] !== $roleId)) {
                throw new WireError('active_role_mismatch', 409, 'The active role changed before selection.');
            }

            return $this->persist($db, $company, $actor, $sessionKey, $role, $old, $receiptKey, $digest, $policy, $traceparent);
        });
    }

    private function boundConnection(string $account, string $company, string $actor): Connection
    {
        $scope = $this->database->scope();
        if ($scope->binding === null || $scope->accountId !== $account || $scope->scopeId !== $company || $scope->actorId !== $actor || $scope->scopeMode->isSystem()) {
            throw new WireError('tenant_scope_mismatch', 403, 'The company must match the admitted tenant scope.');
        }

        return $this->database->connection();
    }

    private function member(Connection $db, string $company, string $actor, bool $write, bool $lock = true): bool
    {
        $query = $db->table('org.org_company_members as m')
            ->join('org.org_companies as c', 'c.id', '=', 'm.company_id')
            ->join('org.org_users as u', 'u.id', '=', 'm.user_id')
            ->where('m.company_id', $company)->where('m.user_id', $actor)
            ->whereNull('m.deleted_at')->whereNull('c.deleted_at')->whereNull('u.deleted_at')
            ->where('u.status', 'active')->where('u.seat_state', '<>', 'deactivated');
        if ($write && $lock) {
            $query->lock('FOR SHARE OF m, c, u NOWAIT');
        }
        $row = $query->first(['c.parent_company_id', 'u.seat_state']);
        if ($row === null) {
            throw new WireError('membership_revoked', 403, 'There is no active membership in the company.');
        }
        if ($write && $row->seat_state !== 'active') {
            throw new WireError('seat_frozen_over_quota', 403, 'The selected seat is frozen.');
        }

        return $row->parent_company_id === null;
    }

    private function session(Connection $db, string $key, string $actor, bool $lock): ?object
    {
        $query = $db->table('access.acc_active_role_sessions')->where('session_key', $key)->where('channel', 'web_session');
        if ($lock) {
            $query->lock('FOR UPDATE NOWAIT');
        }
        $row = $query->selectRaw('*, (expires_at IS NULL OR expires_at > pg_catalog.clock_timestamp()) AS unexpired')->first();
        if ($row !== null && ($row->principal_type !== 'user' || $row->principal_id !== $actor)) {
            throw new WireError('tenant_scope_mismatch', 403, 'The role session is bound to a different principal.');
        }
        if ($row !== null && $row->company_id !== $this->database->scope()->scopeId) {
            throw new WireError('active_role_mismatch', 409, 'The session is bound to a different company.');
        }

        return $row;
    }

    private function roles(Connection $db, string $company, string $actor, bool $lock): array
    {
        $query = $db->table('access.acc_user_role_assignments as a')->join('access.acc_roles as r', 'r.id', '=', 'a.role_id')
            ->where('a.company_id', $company)->where('a.principal_type', 'user')->where('a.principal_id', $actor)
            ->whereNull('a.revoked_at')->whereRaw('(a.expires_at IS NULL OR a.expires_at > pg_catalog.clock_timestamp())')
            ->where('r.azguard_panel', 'crm')->whereNull('r.deleted_at')->where('r.is_archived', false)
            ->where(static fn ($q) => $q->whereNull('r.company_id')->orWhere('r.company_id', $company))
            ->orderByDesc('a.is_default')->orderBy('a.id');
        if ($lock) {
            $query->lock('FOR SHARE OF a NOWAIT');
        }

        return $query->get(['a.id AS assignment_id', 'a.is_default', 'r.id', 'r.code', 'r.role_revision', 'r.company_id'])->all();
    }

    private function target(array $roles, string $id): object
    {
        foreach ($roles as $role) {
            if ($role->id === $id) {
                return $role;
            }
        }

        throw new WireError($roles === [] ? 'no_active_role_in_company' : 'role_inactive', 403, 'The requested role is unavailable.');
    }

    private function policyRow(Connection $db, string $account, bool $lock): object
    {
        $query = $db->table('org.org_entitlement_cache')->where('id', 1)->where('account_id', $account);
        if ($lock) {
            $query->lock('FOR SHARE NOWAIT');
        }

        return $query->first(['payload_jcs', 'ed25519_sig', 'key_id'])
            ?? throw new WireError('entitlement_snapshot_stale', 503, 'No signed entitlement snapshot is available.', true);
    }

    private static function assertHolding(bool $root, stdClass $policy): void
    {
        if (!$root && ($policy->features->{'org.holding_mode'} ?? null) !== true) {
            throw new WireError('tariff_feature_disabled', 403, 'Holding company access is disabled.');
        }
    }

    private static function assertFresh(stdClass $policy): void
    {
        $now = time();
        if (strtotime($policy->issued_at) > $now || strtotime($policy->expires_at) <= $now) {
            throw new WireError('entitlement_snapshot_stale', 503, 'The signed entitlement snapshot is stale.', true);
        }
    }

    private function receipt(Connection $db, string $company, string $account, string $actor, string $key, string $digest): ?array
    {
        $json = $db->table('access.azg_audit_log')->where('type', 'role.switched')->where('panel', 'crm')
            ->where('tenant_id', $account)->where('subject_type', 'user')->where('subject_id', $actor)
            ->whereRaw("payload->>'company_id' = ? AND payload->>'command_key' = ?", [$company, $key])
            ->value('payload');
        if ($json === null) {
            return null;
        }
        $receipt = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (!hash_equals($receipt['input_hash'], $digest)) {
            throw new WireError('idempotency_key_conflict', 409, 'The idempotency key was used for a different selection.');
        }

        return $receipt['response'];
    }

    private function persist(
        Connection $db, string $company, string $actor, string $sessionKey, object $role, ?object $old,
        string $receiptKey, string $digest, stdClass $policy, ?string $traceparent,
    ): array {
        $clock = $db->raw('pg_catalog.clock_timestamp()');
        $values = [
            'active_role_id' => $role->id, 'assignment_id' => $role->assignment_id,
            'bound_role_revision' => (int) $role->role_revision, 'switched_at' => $clock,
            'invalidated_at' => null, 'invalidation_reason' => null,
        ];
        $epoch = ($old === null ? 0 : (int) $old->session_epoch) + 1;
        if ($old === null) {
            $db->table('access.acc_active_role_sessions')->insert($values + [
                'session_key' => $sessionKey, 'channel' => 'web_session', 'principal_type' => 'user',
                'principal_id' => $actor, 'company_id' => $company, 'session_epoch' => $epoch,
            ]);
        } else {
            $db->table('access.acc_active_role_sessions')->where('id', $old->id)->update($values + ['session_epoch' => $epoch]);
        }
        $accessEpoch = $db->selectOne(<<<'SQL'
            INSERT INTO access.acc_epoch_fence AS f (principal_type, principal_id, company_id)
            VALUES ('user', ?, ?) ON CONFLICT (principal_type, principal_id, company_id)
            DO UPDATE SET access_epoch = f.access_epoch + 1, updated_at = pg_catalog.clock_timestamp()
            RETURNING access_epoch
            SQL, [$actor, $company], false);
        $payload = [
            'company_id' => $company, 'user_id' => $actor, 'old_role_id' => $old?->active_role_id,
            'new_role_id' => $role->id, 'role_revision' => (int) $role->role_revision,
            'session_epoch' => $epoch, 'access_epoch' => (int) $accessEpoch->access_epoch,
        ];
        $scope = $this->database->scope();
        // Switching never carries elevated company visibility over from the previous role.
        $response = [
            'company_id' => $company, 'active_role_id' => $role->id, 'role_code' => $role->code,
            'role_revision' => (int) $role->role_revision, 'session_epoch' => $epoch, 'company_mode' => 'scoped',
            'ui_capabilities_hash' => self::capabilitiesHash($company, $role->id, (int) $role->role_revision, $policy->policy_epoch),
            'access_epoch' => (int) $accessEpoch->access_epoch, 'policy_epoch' => $policy->policy_epoch,
        ];
        $auditId = (string) Str::ulid();
        $sequence = $db->table('access.azg_audit_log')->insertGetId([
            'event_id' => $auditId, 'correlation_id' => $auditId, 'type' => 'role.switched', 'panel' => 'crm',
            'tenant_key' => 'account:'.$scope->accountId, 'tenant_type' => 'account', 'tenant_id' => $scope->accountId,
            'subject_type' => 'user', 'subject_id' => $actor, 'actor_type' => 'user', 'actor_id' => $actor,
            'payload' => json_encode($payload + ['command_key' => $receiptKey, 'input_hash' => $digest, 'response' => $response], JSON_THROW_ON_ERROR),
            'occurred_at' => $clock,
        ]);
        $event = $this->outbox->buildEnvelope(
            $this->ids->nextUuidV7(), 'access.active_role.switched', 'crm-core', 'intra_account',
            $scope->accountId, $company, 'company', $company, 'human', $actor, $role->id,
            'access:user:'.$actor, (int) $sequence, $epoch, $traceparent ?? self::newTraceparent(), $payload,
        );
        $receipt = $this->outbox->write($db, $event, self::CONSUMERS);
        if ($receipt->eventId !== $event->eventId) {
            throw new \LogicException('The active role change was not published.');
        }

        return $response;
    }

    public static function newTraceparent(): string
    {
        return '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01';
    }

    public static function capabilitiesHash(string $company, string $role, int $revision, int $policyEpoch): string
    {
        return hash('sha256', implode(':', [$company, $role, (string) $revision, (string) $policyEpoch]));
    }
}
