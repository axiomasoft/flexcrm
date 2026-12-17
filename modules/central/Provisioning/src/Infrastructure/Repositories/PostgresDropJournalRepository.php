<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Repositories;

use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Provisioning\Domain\ProvisioningSaga;
use FlexCrm\Modules\Provisioning\Domain\SagaState;
use FlexCrm\Modules\Provisioning\Infrastructure\PostgresProvisioningCatalog;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use RuntimeException;

final readonly class PostgresDropJournalRepository
{
    public function __construct(
        private PostgresProvisioningConnection $connection,
        private StateMachineSqlGuard $guard,
        private DatabaseManager $database,
    ) {}

    /** @param array<string, mixed> $payload */
    public function recordDropIntent(Connection $db, ProvisioningSaga $saga, object $resource, array $payload): void
    {
        [$claim, $stored] = $this->lockDropClaim($db, $saga, $resource);
        if (($stored['database_oid'] ?? null) !== ($payload['database_oid'] ?? null)
            || (isset($stored['cluster_system_id']) && $stored['cluster_system_id'] !== ($payload['cluster_system_id'] ?? null))) {
            throw new RuntimeException('Physical drop identity does not match the saga.');
        }

        $intent = self::dropIntent($saga, $resource, $payload);
        $status = (clone $claim)->lockForUpdate()->value('status');
        if ($status === 'deleting') {
            self::runningIntent($db, $intent);

            return;
        }
        $changed = $this->guard->runGuarded(
            'provisioning.resource', [PostgresProvisioningConnection::RESOURCES],
            fn (): int => $claim->where('status', 'provisioning')->update(['status' => 'deleting']), $db,
        );
        if ($changed !== 1) {
            throw new RuntimeException('Cannot fence the provisioning claim against activation.');
        }
        $db->table(PostgresProvisioningConnection::LIFECYCLE)->insert($intent + ['id' => UuidV7::generate()]);
    }

    public function recordDropCompletion(Connection $db, ProvisioningSaga $saga, object $resource): void
    {
        [$claim, $stored] = $this->lockDropClaim($db, $saga, $resource);
        if ($claim->lockForUpdate()->value('status') !== 'deleting') {
            throw new RuntimeException('Compensation lost its deleting resource.');
        }
        $journal = self::runningIntent($db, self::dropIntent($saga, $resource, $stored));
        $effect = $journal->database_oid === null ? 'none' : 'dropped';
        $updated = $this->guard->runGuarded(
            'provisioning.lifecycle', [PostgresProvisioningConnection::LIFECYCLE],
            fn (): int => $db->table(PostgresProvisioningConnection::LIFECYCLE)->where('id', $journal->id)
                ->where('key_hash', self::dropKey($saga))->where('operation_key', $saga->id.':'.$saga->attempt)
                ->where('incarnation', $resource->incarnation)->where('status', 'running')->where('receipt_version', 1)
                ->update(['status' => 'succeeded', 'observed_effect' => $effect, 'receipt_version' => 2]),
            $db,
        );
        if ($updated !== 1) {
            throw new RuntimeException('Compensation lost its original drop intent.');
        }
        $db->table(PostgresProvisioningConnection::LIFECYCLE_OUTBOX)->insert([
            'operation_id' => $journal->id, 'resource_ref' => $resource->resource_ref,
            'incarnation' => $resource->incarnation, 'effect' => $effect, 'receipt_version' => 2,
        ]);
    }

    /** @param array<string, mixed> $payload */
    public function beginPhysicalDrop(PostgresProvisioningCatalog $catalog, ProvisioningSaga $saga, object $resource, array $payload): void
    {
        $db = $catalog->catalog();
        $db->transaction(function () use ($db, $catalog, $saga, $resource, $payload): void {
            $catalog->recordDropIntent($db, $saga, $resource, $payload);
            $catalog->update($db, $saga, ['payload_json' => PostgresProvisioningConnection::json($payload)]);
        });
    }

    /** @param array<string, mixed> $payload */
    public function completeRetryCleanup(PostgresProvisioningCatalog $catalog, ProvisioningSaga $saga, object $resource, array $payload): void
    {
        $db = $catalog->catalog();
        $db->transaction(function () use ($db, $catalog, $saga, $resource, $payload): void {
            if ($saga->state !== SagaState::RetryCleanup) {
                throw new RuntimeException('Expected a retry cleanup saga.');
            }
            $catalog->recordDropCompletion($db, $saga, $resource);
            $claim = self::boundResource($db, $saga, $resource);
            $incarnation = UuidV7::generate();
            $updated = $this->guard->runGuarded(
                'provisioning.resource', [PostgresProvisioningConnection::RESOURCES],
                fn (): int => $claim->where('status', 'deleting')
                    ->update(['incarnation' => $incarnation, 'status' => 'provisioning']),
                $db,
            );
            if ($updated !== 1) {
                throw new RuntimeException('Provisioning claim changed after the database drop.');
            }
            $catalog->advance($db, $saga, SagaState::DbCloning, [
                'attempt_count' => $saga->attempt + 1,
                'payload_json' => PostgresProvisioningConnection::json($payload),
                'next_retry_at' => $db->raw('pg_catalog.now() + pg_catalog.make_interval(secs => '.$saga->backoffSeconds().')'),
            ]);
        });
    }

    /** @param array<string, mixed> $payload */
    public function completeCompensation(PostgresProvisioningCatalog $catalog, ProvisioningSaga $saga, ?object $resource, array $payload): void
    {
        $db = $catalog->catalog();
        $db->transaction(function () use ($db, $catalog, $saga, $resource, $payload): void {
            if ($saga->state !== SagaState::Compensating || $saga->leaseOwner === null) {
                throw new RuntimeException('Expected a compensating saga.');
            }
            if ($resource !== null) {
                $catalog->recordDropCompletion($db, $saga, $resource);
                $claim = self::boundResource($db, $saga, $resource);
                $released = $this->guard->runGuarded(
                    'provisioning.resource', [PostgresProvisioningConnection::RESOURCES],
                    fn (): int => $claim->where('status', 'deleting')
                        ->update(['capacity_released' => true, 'status' => 'deleted', 'deleted_at' => $db->raw('pg_catalog.now()')]),
                    $db,
                );
                if ($released !== 1 || $db->table(PostgresProvisioningConnection::CLUSTERS)->where('id', $resource->cluster_id)
                    ->where('database_count', '>', 0)->decrement('database_count') !== 1) {
                    throw new RuntimeException('Provisioning capacity release could not be accounted for.');
                }
            } else {
                $catalog->lockSaga($db, $saga);
                $catalog->lockedUnactivatedAccount($db, $saga);
                if (self::resourceQuery($db, $saga)->exists()
                    || !$db->table(PostgresProvisioningConnection::SAGAS)->where('id', $saga->id)
                        ->where('account_id', $saga->accountId)->whereNull('cluster_id')->whereNull('database_name')->exists()) {
                    throw new RuntimeException('Cannot release an account with an outstanding resource.');
                }
            }
            $failed = $this->guard->runGuarded(
                'provisioning.account', [PostgresProvisioningConnection::ACCOUNTS],
                fn (): int => $db->table(PostgresProvisioningConnection::ACCOUNTS)->where('id', $saga->accountId)
                    ->where('tenant_resource_ref', 'account:'.$saga->accountId)
                    ->where('status', 'provisioning')->whereNull('activated_at')->whereNull('deleted_at')
                    ->update(['status' => 'failed']),
                $db,
            );
            if ($failed !== 1) {
                throw new RuntimeException('Compensating account changed before release.');
            }
            $catalog->advance($db, $saga, SagaState::FailedCompensated, [
                'payload_json' => PostgresProvisioningConnection::json($payload), 'completed_at' => $db->raw('pg_catalog.now()'),
            ]);
        });
    }

    public static function assertGeneration(Connection $db, string $expected, bool $lock = false): void
    {
        $query = $db->table(PostgresProvisioningConnection::CONTROL)->useWritePdo()->where('id', 1);
        if ($lock) {
            $query->sharedLock();
        }
        if ($query->value('recovery_generation') !== $expected) {
            throw new RuntimeException('Control catalog is fenced by the recovery generation.');
        }
    }

    public static function resourceQuery(Connection $db, ProvisioningSaga $saga): Builder
    {
        return $db->table(PostgresProvisioningConnection::RESOURCES)->where('resource_ref', 'account:'.$saga->accountId);
    }

    public static function boundResource(Connection $db, ProvisioningSaga $saga, object $resource): Builder
    {
        self::assertGeneration($db, $resource->recovery_generation, lock: true);
        if ($resource->resource_ref !== 'account:'.$saga->accountId
            || !$db->table(PostgresProvisioningConnection::SAGAS)->where('id', $saga->id)
                ->where('account_id', $saga->accountId)->where('attempt_count', $saga->attempt)
                ->where('resource_ref', $resource->resource_ref)->where('cluster_id', $resource->cluster_id)
                ->where('database_name', $resource->database_name)->exists()) {
            throw new RuntimeException('Resource identity does not match the provisioning saga.');
        }

        return self::resourceQuery($db, $saga)->where('id', $resource->id)
            ->where('incarnation', $resource->incarnation)->where('route_revision', $resource->route_revision)
            ->where('recovery_generation', $resource->recovery_generation)->where('cluster_id', $resource->cluster_id)
            ->where('database_name', $resource->database_name)->where('capacity_released', false);
    }

    /** @return array{Builder, array<string, mixed>} */
    private function lockDropClaim(Connection $db, ProvisioningSaga $saga, object $resource): array
    {
        if ($db !== $this->database->connection('control_plane') || $db->transactionLevel() < 1 || !$db->getPdo()->inTransaction()
            || $saga->leaseOwner === null || !in_array($saga->state, [SagaState::RetryCleanup, SagaState::Compensating], true)) {
            throw new RuntimeException('A physical drop requires a leased cleanup saga in a control_plane transaction.');
        }
        $this->connection->lockSaga($db, $saga);
        $account = $this->connection->lockedUnactivatedAccount($db, $saga);
        if ($account->tenant_resource_ref !== $resource->resource_ref) {
            throw new RuntimeException('Drop resource is not bound to the account.');
        }
        $stored = $db->table(PostgresProvisioningConnection::SAGAS)->where('id', $saga->id)->value('payload_json');

        return [self::boundResource($db, $saga, $resource), json_decode($stored, true, flags: JSON_THROW_ON_ERROR)];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private static function dropIntent(ProvisioningSaga $saga, object $resource, array $payload): array
    {
        $key = self::dropKey($saga);
        $claim = [
            'resource_ref' => $resource->resource_ref, 'incarnation' => $resource->incarnation,
            'cluster_id' => $resource->cluster_id, 'database_name' => $resource->database_name,
            'route_revision' => $resource->route_revision, 'recovery_generation' => $resource->recovery_generation,
            'database_oid' => $payload['database_oid'] ?? null,
        ];
        $digest = hash('sha256', PostgresProvisioningConnection::json($claim + ['system_id' => $payload['cluster_system_id']]));

        return $claim + [
            'key_hash' => $key, 'key_namespace' => 'provisioning-saga',
            'operation_key' => $saga->id.':'.$saga->attempt, 'input_digest' => $key, 'intent_digest' => $digest,
            'kind' => 'drop_unactivated', 'purpose_ref' => 'saga:drop_unactivated',
            'status' => 'running', 'attempt_generation' => 1, 'receipt_version' => 1, 'observed_effect' => 'none',
        ];
    }

    /** @param array<string, mixed> $intent */
    private static function runningIntent(Connection $db, array $intent): object
    {
        return $db->table(PostgresProvisioningConnection::LIFECYCLE)->where($intent)->lockForUpdate()->first()
            ?? throw new RuntimeException('Compensation lost its original drop intent.');
    }

    private static function dropKey(ProvisioningSaga $saga): string
    {
        return hash('sha256', 'provisioning-saga:drop:v1:'.$saga->id.':'.$saga->attempt);
    }
}
