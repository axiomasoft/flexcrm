<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure;

use DateTimeImmutable;
use FlexChassis\Outbox\Intent\UuidV7;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexCrm\Modules\Provisioning\Application\ProvisionAccountStore;
use FlexCrm\Modules\Provisioning\Application\SagaLeaseStore;
use FlexCrm\Modules\Provisioning\Contracts\ProvisionAccountCommand;
use FlexCrm\Modules\Provisioning\Contracts\ProvisionedAccountReceipt;
use FlexCrm\Modules\Provisioning\Contracts\ProvisioningProblem;
use FlexCrm\Modules\Provisioning\Domain\ProvisioningSaga;
use FlexCrm\Modules\Provisioning\Domain\SagaState;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\SchemaDigestCalculator;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use Illuminate\Database\Query\Builder;
use PDO;
use RuntimeException;
use Tenant\Postgres\Internal\Binding\PostgresBindingChecks;
use Throwable;

require_once dirname(__DIR__).'/Application/ProvisionAccountHandler.php';
require_once dirname(__DIR__).'/Application/SagaWatchdogService.php';

final readonly class PostCloneVerifier
{
    private const string MARKER = 'SELECT protocol, owner_id, resource_ref, incarnation, recovery_generation FROM public.tenant_binding';

    public function __construct(private SchemaDigestCalculator $digest) {}

    /** @return array<string, string> */
    public function template(PDO $pdo, string $name, int $version, string $expectedHash): array
    {
        $pdo->beginTransaction();
        try {
            $pdo->exec('SET LOCAL ROLE cp_owner');
            $marker = self::readMarker($pdo);
            $canonical = $marker['protocol'] === 'tenant.binding/1' && $marker['resource_ref'] === 'template:'.$name;
            // P2.3 published this marker format. Accept it only on the exact verified template.
            $legacy = $marker['protocol'] === 'tenant-postgres/v1' && $marker['resource_ref'] === 'template:v'.$version;
            if ((!$canonical && !$legacy) || $marker['owner_id'] !== 'tenant-postgres'
                || preg_match(ProvisionAccountCommand::UUID_V7, $marker['incarnation']) !== 1
                || preg_match('/\A[0-9a-f]{32}\z/', $marker['recovery_generation']) !== 1) {
                throw new RuntimeException('Template marker does not match the catalog.');
            }
            self::assertPublicSurface($pdo);
            $tables = $pdo->query(<<<'SQL'
                SELECT count(*) FROM pg_catalog.pg_class c
                JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                WHERE n.nspname = 'org' AND c.relkind = 'r' AND c.relname IN (
                    'org_companies', 'org_users', 'org_departments', 'org_company_members', 'org_entitlement_cache'
                )
                SQL)->fetchColumn();
            if ((int) $tables !== 5) {
                throw new RuntimeException('Template schema does not match the qualified P2.6 catalog.');
            }
            $this->assertSchemaHash($pdo, $expectedHash);
            $pdo->commit();

            return $marker;
        } catch (Throwable $failure) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $failure;
        }
    }

    public function assertSchemaHash(PDO $pdo, string $expectedHash): void
    {
        // GoldenTemplateBuilder fingerprints the catalog with the direct connection's standard path.
        $pdo->exec('SET search_path = "$user", public');
        try {
            if (!hash_equals($expectedHash, $this->digest->calculateTenantPostgresCatalogHash($pdo))) {
                throw new RuntimeException('Database schema does not match the qualified template.');
            }
        } finally {
            $pdo->exec('SET search_path = pg_catalog, pg_temp');
        }
    }

    /** @return array<string, string> */
    public static function readMarker(PDO $pdo, bool $lock = false): array
    {
        $rows = $pdo->query(self::MARKER.($lock ? ' FOR UPDATE' : ''))->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) !== 1) {
            throw new RuntimeException('Expected exactly one tenant binding marker.');
        }

        return $rows[0];
    }

    /** @return array<string, string> */
    public static function expected(object $resource): array
    {
        return [
            'protocol' => 'tenant.binding/1', 'owner_id' => 'tenant-postgres', 'resource_ref' => $resource->resource_ref,
            'incarnation' => $resource->incarnation, 'recovery_generation' => $resource->recovery_generation,
        ];
    }

    public function verify(PDO $runtime, object $resource): void
    {
        if ($runtime->query('SELECT current_user')->fetchColumn() !== 'crm_core_runtime'
            || $runtime->query('SELECT pg_catalog.current_database()')->fetchColumn() !== $resource->database_name) {
            throw new RuntimeException('The negative probe requires a direct runtime login.');
        }
        PostgresBindingChecks::verifyPdo($runtime, $resource->resource_ref, $resource->incarnation, $resource->recovery_generation);
        self::assertPublicSurface($runtime);

        // A fresh non-privileged session with no account or company GUCs must see zero seeded rows.
        $rows = $runtime->query(<<<'SQL'
            SELECT (SELECT count(*) FROM org.org_users)
                 + (SELECT count(*) FROM org.org_companies)
                 + (SELECT count(*) FROM org.org_departments)
                 + (SELECT count(*) FROM org.org_company_members)
            SQL)->fetchColumn();
        if ((int) $rows !== 0) {
            throw new RuntimeException('Runtime RLS exposed tenant rows to an unbound session.');
        }
    }

    private static function assertPublicSurface(PDO $pdo): void
    {
        $relations = $pdo->query(<<<'SQL'
            SELECT c.relname FROM pg_catalog.pg_class c
            JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = 'public' AND c.relkind IN ('r', 'p', 'v', 'm', 'f')
            SQL)->fetchAll(PDO::FETCH_COLUMN);
        if ($relations !== ['tenant_binding']) {
            throw new RuntimeException('Unexpected relations in the public schema.');
        }
    }
}

final readonly class PostgresProvisioningCatalog implements ProvisionAccountStore, SagaLeaseStore
{
    public const string SAGAS = 'provisioning.cp_provisioning_sagas';
    public const string ACCOUNTS = 'provisioning.cp_accounts';
    public const string RESOURCES = 'provisioning.tenant_pg_resources';
    private const string CONTROL = 'provisioning.tenant_pg_control';
    private const string ROUTES = 'provisioning.cp_control_routes';
    private const string LIFECYCLE = 'provisioning.tenant_pg_lifecycle_operations';
    private const string LIFECYCLE_OUTBOX = 'provisioning.tenant_pg_lifecycle_outbox';

    public function __construct(private DatabaseManager $database) {}

    public function admit(ProvisionAccountCommand $command, string $traceparent): ProvisionedAccountReceipt
    {
        $deadline = hrtime(true) + 200_000_000;
        $db = $this->catalog();
        try {
            return $db->transaction(function () use ($db, $command, $traceparent, $deadline): ProvisionedAccountReceipt {
                $remaining = self::remainingAdmissionTime($deadline).'ms';
                $db->selectOne(<<<'SQL'
                    SELECT pg_catalog.set_config('transaction_timeout', ?, true),
                           pg_catalog.set_config('statement_timeout', ?, true),
                           pg_catalog.set_config('lock_timeout', '75ms', true)
                    SQL, [$remaining, $remaining], false);
                $lock = $db->selectOne(
                    'SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 0)) AS acquired',
                    ['provisioning:signup:'.$command->signupKey], false,
                );
                if ($lock->acquired !== true) {
                    throw ProvisionAccountCommand::problem('command_in_progress', 409, 'Provisioning admission is in progress.', true, 1);
                }
                $hash = substr($command->inputHash, strlen('jcs-sha256-v1:'));
                $existing = $db->table(self::SAGAS)->useWritePdo()->where('signup_key', $command->signupKey)
                    ->selectRaw("*, pg_catalog.encode(input_hash, 'hex') AS hash_hex")->first();
                if ($existing !== null) {
                    $prior = json_decode(json_decode($existing->payload_json, true, flags: JSON_THROW_ON_ERROR)['command'],
                        true, flags: JSON_THROW_ON_ERROR);
                    if (!hash_equals($existing->hash_hex, $hash)
                        || $prior['scenario_preset'] !== $command->scenarioPreset || ($prior['is_sim_resource'] ?? false) !== $command->isSimResource) {
                        throw ProvisionAccountCommand::problem('signup_key_conflict', 409, 'This signup key already identifies a different command.');
                    }

                    self::assertAdmissionTime($deadline);

                    return new ProvisionedAccountReceipt($existing, replayed: true);
                }

                $owner = $this->owner($db, $command);
                $accountId = UuidV7::generate();
                $sagaId = UuidV7::generate();
                $resourceRef = 'account:'.$accountId;
                $db->table(self::ACCOUNTS)->insert([
                    'id' => $accountId, 'slug' => $command->account->slug, 'signup_key' => $command->signupKey,
                    'tenant_resource_ref' => $resourceRef, 'owner_identity_id' => $owner['id'],
                    'org_mode' => $command->account->org_mode, 'base_plan_version' => $command->entitlements->base_plan_version,
                    'is_sim_resource' => $command->isSimResource, 'status' => 'provisioning',
                ]);
                $row = [
                    'id' => $sagaId, 'operation_id' => $command->operationId, 'account_id' => $accountId,
                    'signup_key' => $command->signupKey, 'resource_ref' => $resourceRef,
                    'state' => SagaState::Received->value, 'input_hash' => '\x'.$hash,
                    'payload_json' => json_encode([
                        'command' => $command->canonicalJson, 'input_hash' => $command->inputHash, 'traceparent' => $traceparent, 'owner' => $owner,
                    ], JSON_THROW_ON_ERROR),
                    'lease_expires_at' => $db->raw('pg_catalog.now()'),
                ];
                $db->table(self::SAGAS)->insert($row);
                self::assertAdmissionTime($deadline);

                return new ProvisionedAccountReceipt((object) $row);
            });
        } catch (QueryException $failure) {
            $sqlstate = $failure->errorInfo[0] ?? null;
            if (in_array($sqlstate, ['57014', '55P03', '25P04'], true)) {
                throw self::admissionTimeout();
            }
            if ($sqlstate === '23505') {
                throw ProvisionAccountCommand::problem('provisioning_conflict', 409, 'A provisioning identifier or owner email is already in use.');
            }
            throw $failure;
        }
    }

    private static function remainingAdmissionTime(int $deadline): int
    {
        $milliseconds = intdiv($deadline - hrtime(true), 1_000_000);
        if ($milliseconds <= 0) {
            throw self::admissionTimeout();
        }
        return $milliseconds;
    }

    private static function assertAdmissionTime(int $deadline): void
    {
        if ($deadline <= hrtime(true)) {
            throw self::admissionTimeout();
        }
    }

    private static function admissionTimeout(): ProvisioningProblem
    {
        return ProvisionAccountCommand::problem('provisioning_admission_timeout', 503, 'Provisioning admission reached its time limit.', true, 1);
    }

    public function status(string $id): ProvisionedAccountReceipt
    {
        $row = $this->catalog()->table(self::SAGAS.' as saga')->useWritePdo()
            ->leftJoin(self::RESOURCES.' as resource', 'resource.resource_ref', '=', 'saga.resource_ref')
            ->where('saga.id', $id)->first(['saga.*', 'resource.capacity_released']);
        if ($row === null) {
            throw ProvisionAccountCommand::problem('saga_not_found', 404, 'Provisioning saga was not found.');
        }

        return new ProvisionedAccountReceipt($row);
    }

    public function catalog(): Connection
    {
        $db = $this->database->connection('control_plane');
        if ($db->transactionLevel() !== 0 || $db->getPdo()->inTransaction()) {
            throw new RuntimeException('Provisioning requires a top-level control-plane connection.');
        }
        $actual = $db->selectOne(
            "SELECT pg_catalog.current_database() AS name, current_user AS role, pg_catalog.current_setting('server_version_num')::integer / 10000 AS major",
            [], false,
        );
        if ($actual->name !== $db->getDatabaseName() || $actual->role !== $db->getConfig('username') || (int) $actual->major !== 19) {
            throw new RuntimeException('Control-plane database or PostgreSQL major version mismatch.');
        }

        return $db;
    }

    private function owner(Connection $db, ProvisionAccountCommand $command): array
    {
        $owner = $command->owner;
        $row = [
            'id' => $owner->identity_id ?? UuidV7::generate(), 'primary_email' => $owner->email,
            'phone' => $owner->phone ?? null, 'full_name' => $owner->full_name, 'default_locale' => $owner->locale ?? 'ru-RU',
        ];
        if (isset($owner->identity_id)) {
            $identity = $db->table('identity.cp_identities')->where('id', $owner->identity_id)->where('status', 'active')
                ->whereNull('deleted_at')->whereRaw('email_normalized = pg_catalog.lower(pg_catalog.btrim(?))', [$owner->email])
                ->sharedLock()->first(array_keys($row));
            if ($identity === null) {
                throw ProvisionAccountCommand::problem('owner_identity_unavailable', 409, 'The requested owner identity could not be verified.');
            }
            $row = (array) $identity;
        } else {
            // The email unique index rejects collisions. Only an explicit identity can link an account.
            $db->table('identity.cp_identities')->insert($row);
        }
        $row['timezone'] = $owner->timezone ?? 'Europe/Moscow';

        return $row;
    }

    public function activate(Connection $db, ProvisioningSaga $saga, object $resource, string $direct, string $pooler): bool
    {
        return $db->transaction(function () use ($db, $saga, $resource, $direct, $pooler): bool {
            $this->lockSaga($db, $saga);
            if ($db->table(self::CONTROL)->where('id', 1)->sharedLock()->value('recovery_generation') !== $resource->recovery_generation) {
                throw new RuntimeException('Control catalog is fenced by the recovery generation.');
            }
            $payload = $saga->payload;
            if ($saga->state === SagaState::Verified) {
                $account = $this->lockedUnactivatedAccount($db, $saga);
                $company = $payload['primary_company_id'];
                $owner = $db->table('identity.cp_identities')->where('id', $account->owner_identity_id)
                    ->where('status', 'active')->whereNull('deleted_at')->sharedLock()->first(['id']);
                if ($owner === null) {
                    return $this->advance($db, $saga, SagaState::Compensating, ['last_error_code' => 'owner_identity_unavailable']);
                }
                $update = $db->table(self::RESOURCES)->where('resource_ref', 'account:'.$saga->accountId)->where('incarnation', $resource->incarnation)
                    ->where('status', 'provisioning')->where('capacity_released', false)->update(['status' => 'active']);
                if ($update !== 1) {
                    throw new RuntimeException('The verified provisioning claim changed before activation.');
                }
                $db->table(self::ROUTES)->upsert([[
                    'account_id' => $saga->accountId, 'cluster_id' => $resource->cluster_id,
                    'database_name' => $resource->database_name, 'incarnation' => $resource->incarnation,
                    'route_revision' => $resource->route_revision, 'recovery_generation' => $resource->recovery_generation,
                    'route_state' => 'active', 'pooler_dsn_ref' => $pooler, 'direct_dsn_ref' => $direct,
                    'updated_at' => $db->raw('pg_catalog.now()'),
                ]], ['account_id']);
                $db->table('identity.cp_identity_accounts')->insert([
                    'identity_id' => $owner->id, 'account_id' => $saga->accountId, 'is_owner' => true, 'last_company_id' => $company,
                ]);
                $activated = $db->selectOne(<<<'SQL'
                    UPDATE provisioning.cp_accounts
                       SET status = 'active', activated_at = pg_catalog.now(), updated_at = pg_catalog.now()
                     WHERE id = ? AND activated_at IS NULL RETURNING activated_at
                    SQL, [$saga->accountId], false);
                $payload['receipt'] = [
                    'account_id' => $saga->accountId, 'account_hex' => str_replace('-', '', $saga->accountId),
                    'db_name' => $resource->database_name, 'cluster_id' => $resource->cluster_id,
                    'incarnation' => $resource->incarnation, 'recovery_generation' => $resource->recovery_generation,
                    'owner_identity_id' => $owner->id, 'primary_company_id' => $company, 'policy_epoch' => (int) $account->policy_epoch,
                    'activated_at' => ProvisionedAccountReceipt::utcTimestamp($activated->activated_at),
                ];
                $this->advance($db, $saga, SagaState::Activated, ['payload_json' => self::json($payload)]);
                $saga = new ProvisioningSaga($saga->id, $saga->accountId, SagaState::Activated, $saga->attempt, $saga->leaseOwner, $payload);
            }
            $this->publishActivation($db, $saga);

            return $this->advance($db, $saga, SagaState::Completed, [
                'last_error_code' => null, 'completed_at' => $db->raw('pg_catalog.now()'),
            ]);
        });
    }

    private function publishActivation(Connection $db, ProvisioningSaga $saga): void
    {
        $payload = $saga->payload['receipt'];
        $writer = new OutboxWriter(rejectFloats: true);
        $event = $writer->buildEnvelope(
            eventId: $saga->id, eventType: 'tenancy.account.activated', producerCell: 'control-plane',
            routingScope: 'cross_plane', accountId: $saga->accountId, scopeId: null, originScopeType: 'control_plane',
            originScopeId: $saga->accountId, actorType: 'system', actorId: null, activeRoleId: null,
            orderingKey: 'account:'.$saga->accountId, orderingSeq: 1, revision: 1, traceparent: $saga->payload['traceparent'],
            payload: $payload + ['saga_id' => $saga->id], occurredAt: new DateTimeImmutable($payload['activated_at']),
        );
        $receipt = $writer->write($db, $event);
        if ($receipt->eventId !== $event->eventId) {
            throw new RuntimeException('Activation outbox receipt did not match the event.');
        }
    }

    public function lockedUnactivatedAccount(Connection $db, ProvisioningSaga $saga): object
    {
        $account = $db->table(ProvisionAccountHandler::ACCOUNTS)->where('id', $saga->accountId)->lockForUpdate()->first();
        ProvisioningSaga::assertUnactivated($account ?? throw new RuntimeException('Provisioning account disappeared.'));

        return $account;
    }

    private function owned(Connection $db, ProvisioningSaga $saga): Builder
    {
        return $db->table(ProvisionAccountHandler::SAGAS)->where('id', $saga->id)
            ->where('lease_owner', $saga->leaseOwner)->where('state', $saga->state->value)
            ->where('lease_expires_at', '>', $db->raw('pg_catalog.clock_timestamp()'));
    }

    public function lockSaga(Connection $db, ProvisioningSaga $saga): void
    {
        if ($this->owned($db, $saga)->lockForUpdate()->first(['id']) === null) {
            throw new RuntimeException('Provisioning saga lease was lost.');
        }
    }

    public function advance(Connection $db, ProvisioningSaga $saga, SagaState $next, array $changes = []): bool
    {
        $saga->assertTransition($next);
        if ($next->terminal()) {
            $changes += ['lease_expires_at' => null, 'lease_owner' => null, 'next_retry_at' => null];
        }
        $this->update($db, $saga, ['state' => $next->value] + $changes);

        return !$next->terminal();
    }

    public function update(Connection $db, ProvisioningSaga $saga, array $changes): void
    {
        if ($saga->leaseOwner === null || $this->owned($db, $saga)->update($changes + ['updated_at' => $db->raw('pg_catalog.now()')]) !== 1) {
            throw new RuntimeException('Provisioning saga lease was lost.');
        }
    }

    private static function json(array $payload): string
    {
        return json_encode($payload, JSON_THROW_ON_ERROR);
    }

    public function recordDropIntent(Connection $db, ProvisioningSaga $saga, object $resource, array $payload): void
    {
        $key = self::dropKey($saga);
        $oid = $payload['database_oid'] ?? null;
        $claim = [
            'resource_ref' => $resource->resource_ref, 'incarnation' => $resource->incarnation,
            'cluster_id' => $resource->cluster_id, 'database_name' => $resource->database_name,
            'route_revision' => $resource->route_revision, 'recovery_generation' => $resource->recovery_generation,
            'database_oid' => $oid,
        ];
        $digest = hash('sha256', self::json($claim + ['system_id' => $payload['cluster_system_id']]));
        $journal = $db->table(self::LIFECYCLE)->where('key_hash', $key)->lockForUpdate()->first();
        if ($journal !== null) {
            if ($journal->status !== 'running' || !hash_equals($journal->intent_digest, $digest)) {
                throw new RuntimeException('Compensation retry does not match its original drop intent.');
            }
            return;
        }
        $db->table(self::LIFECYCLE)->insert($claim + [
            'id' => UuidV7::generate(), 'key_hash' => $key, 'key_namespace' => 'provisioning-saga',
            'operation_key' => $saga->id.':'.$saga->attempt, 'input_digest' => $key, 'intent_digest' => $digest,
            'kind' => 'drop_unactivated', 'purpose_ref' => 'saga:drop_unactivated',
            'status' => 'running', 'attempt_generation' => 1, 'receipt_version' => 1, 'observed_effect' => 'none',
        ]);
    }

    public function recordDropCompletion(Connection $db, ProvisioningSaga $saga, object $resource): void
    {
        $journal = $db->table(self::LIFECYCLE)->where('key_hash', self::dropKey($saga))
            ->where('incarnation', $resource->incarnation)->where('status', 'running')->lockForUpdate()->first();
        if ($journal === null) {
            throw new RuntimeException('Compensation lost its original drop intent.');
        }
        $effect = $journal->database_oid === null ? 'none' : 'dropped';
        $db->table(self::LIFECYCLE)->where('id', $journal->id)
            ->update(['status' => 'succeeded', 'observed_effect' => $effect, 'receipt_version' => 2]);
        $db->table(self::LIFECYCLE_OUTBOX)->insert([
            'operation_id' => $journal->id, 'resource_ref' => $resource->resource_ref,
            'incarnation' => $resource->incarnation, 'effect' => $effect, 'receipt_version' => 2,
        ]);
    }

    private static function dropKey(ProvisioningSaga $saga): string
    {
        return hash('sha256', 'provisioning-saga:drop:v1:'.$saga->id.':'.$saga->attempt);
    }

    public function claim(?string $id): ?ProvisioningSaga
    {
        $db = $this->catalog();
        $lease = UuidV7::generate();

        return $db->transaction(static function () use ($db, $lease, $id): ?ProvisioningSaga {
            $now = $db->raw('pg_catalog.clock_timestamp()');
            $query = $db->table(self::SAGAS)
                ->whereNotIn('state', [SagaState::Completed->value, SagaState::FailedCompensated->value])
                ->where(static fn ($q) => $q->whereNull('lease_expires_at')->orWhere('lease_expires_at', '<=', $now))
                ->where(static fn ($q) => $q->whereNull('next_retry_at')->orWhere('next_retry_at', '<=', $now));
            if ($id !== null) {
                $query->where('id', $id);
            }
            $row = $query->orderBy('created_at')->orderBy('id')->lock('FOR UPDATE SKIP LOCKED')->first();
            if ($row === null) {
                return null;
            }
            $db->table(self::SAGAS)->where('id', $row->id)->update([
                'lease_owner' => $lease, 'next_retry_at' => null,
                'lease_expires_at' => $db->raw("pg_catalog.clock_timestamp() + pg_catalog.make_interval(secs => ".ProvisioningSaga::LEASE_SECONDS.")"),
            ]);
            $row->lease_owner = $lease;

            return ProvisioningSaga::fromRow($row);
        });
    }

    public function refresh(string $id): ?ProvisioningSaga
    {
        $row = $this->catalog()->table(self::SAGAS)->useWritePdo()->where('id', $id)->first();

        return $row === null ? null : ProvisioningSaga::fromRow($row);
    }

    public function alert(ProvisioningSaga $saga): void
    {
        $db = $this->catalog();
        $this->update($db, $saga, ['alerted_at' => $db->raw('pg_catalog.now()')]);
    }

    public function defer(string $id, string $lease): void
    {
        $db = $this->catalog();
        $db->table(self::SAGAS)->where('id', $id)->where('lease_owner', $lease)
            ->where('lease_expires_at', '>', $db->raw('pg_catalog.clock_timestamp()'))->update([
                'next_retry_at' => $db->raw('pg_catalog.clock_timestamp() + pg_catalog.make_interval(secs => '.ProvisioningSaga::HEARTBEAT_SECONDS.')'),
                'last_error_code' => $db->raw("COALESCE(last_error_code, 'provisioning_step_unavailable')"),
            ]);
    }

    public function release(string $id, string $lease): void
    {
        $db = $this->catalog();
        $db->table(self::SAGAS)->where('id', $id)->where('lease_owner', $lease)
            ->update(['lease_owner' => null, 'lease_expires_at' => $db->raw('pg_catalog.clock_timestamp()')]);
    }
}
