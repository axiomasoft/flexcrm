<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Infrastructure\Entitlements;

use Closure;
use FlexChassis\Kernel\Database\TenantBindingMismatchException;
use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Scope\ScopeContext;
use Illuminate\Database\PostgresConnection;
use stdClass;

readonly class TenantEntitlementCacheRepository
{
    /** @param Closure(string, bool): array{PostgresConnection, ScopeContext, string} $boundConnection */
    public function __construct(private Closure $boundConnection) {}

    public function find(string $accountId): ?stdClass
    {
        return $this->bound($accountId, false, static fn (PostgresConnection $db): ?stdClass =>
            $db->table('org.org_entitlement_cache')->useWritePdo()->where('id', 1)->first(),
        );
    }

    /** Validated claims and their detached signature must come from the local verifier. */
    public function store(string $accountId, stdClass $claims, string $payload, string $signatureHex): bool
    {
        if ($claims->account_id !== $accountId) {
            throw new TenantBindingMismatchException('Entitlement snapshot account does not match the tenant.');
        }

        return $this->bound($accountId, true, static fn (PostgresConnection $db): bool => $db->affectingStatement(<<<'SQL'
            INSERT INTO org.org_entitlement_cache (
                id, account_id, policy_epoch, base_plan_version, org_mode, payload_json, payload_jcs,
                key_id, ed25519_sig, issued_at, expires_at, stale_until
            ) VALUES (1, ?, ?, ?, ?, ?::jsonb, ?, ?, ?, ?, ?, ?)
            ON CONFLICT (id) DO UPDATE SET
                policy_epoch = EXCLUDED.policy_epoch, base_plan_version = EXCLUDED.base_plan_version,
                org_mode = EXCLUDED.org_mode, payload_json = EXCLUDED.payload_json, payload_jcs = EXCLUDED.payload_jcs,
                key_id = EXCLUDED.key_id, ed25519_sig = EXCLUDED.ed25519_sig, issued_at = EXCLUDED.issued_at,
                expires_at = EXCLUDED.expires_at, stale_until = EXCLUDED.stale_until, synced_at = pg_catalog.now()
            WHERE org_entitlement_cache.account_id = EXCLUDED.account_id
              AND (EXCLUDED.policy_epoch > org_entitlement_cache.policy_epoch
                OR (EXCLUDED.policy_epoch = org_entitlement_cache.policy_epoch
                    AND EXCLUDED.payload_json->>'policy_digest' = org_entitlement_cache.payload_json->>'policy_digest'
                    AND EXCLUDED.issued_at > org_entitlement_cache.issued_at))
            SQL, [
                $accountId, $claims->policy_epoch, $claims->slots->{'base:plan'}->plan_version, $claims->org_mode,
                $payload, $payload, $claims->key_id, $signatureHex, $claims->issued_at, $claims->expires_at, $claims->read_stale_until,
            ]) === 1,
        );
    }

    private function bound(string $accountId, bool $write, Closure $work): mixed
    {
        [$db, $scope, $database] = ($this->boundConnection)($accountId, $write);
        $login = $db->getConfig('username');
        if ($scope->accountId !== $accountId || $scope->binding?->recoveryGeneration === null || $database === ''
            || $db->getDatabaseName() !== $database || $db->getTablePrefix() !== '' || $db->transactionLevel() !== 0
            || !in_array($login, ['crm_core_runtime', 'crm_core_worker'], true)) {
            throw new TenantBindingMismatchException('Invalid entitlement cache connection binding.');
        }

        $guarded = static function (PostgresConnection $db) use ($database, $login, $work): mixed {
            if ($db->scalar(<<<'SQL'
                SELECT pg_catalog.current_database() = ? AND session_user = ? AND current_user = session_user
                    AND pg_catalog.current_setting('server_version_num')::int / 10000 = 19
                    AND NOT (rolsuper OR rolbypassrls OR rolcreaterole OR rolcreatedb OR rolreplication)
                FROM pg_catalog.pg_roles WHERE rolname = current_user
                SQL, [$database, $login], false) !== true) {
                throw new TenantBindingMismatchException('Entitlement cache used an unexpected PostgreSQL database or role.');
            }

            return $work($db);
        };

        return $write ? TenantSqlTransaction::run($db, $scope, $guarded) : TenantSqlTransaction::readOnly($db, $scope, $guarded);
    }
}
