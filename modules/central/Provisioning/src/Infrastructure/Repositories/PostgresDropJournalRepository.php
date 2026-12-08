<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Repositories;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Provisioning\Domain\ProvisioningSaga;
use FlexCrm\Modules\Provisioning\Domain\SagaState;
use FlexCrm\Modules\Provisioning\Infrastructure\PostgresProvisioningCatalog;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use RuntimeException;

final readonly class PostgresDropJournalRepository
{
    /** @param array<string, mixed> $payload */
    public function recordDropIntent(Connection $db, ProvisioningSaga $saga, object $resource, array $payload): void
    {
        $key = self::dropKey($saga);
        $claim = [
            'resource_ref' => $resource->resource_ref, 'incarnation' => $resource->incarnation,
            'cluster_id' => $resource->cluster_id, 'database_name' => $resource->database_name,
            'route_revision' => $resource->route_revision, 'recovery_generation' => $resource->recovery_generation,
            'database_oid' => $payload['database_oid'] ?? null,
        ];
        $digest = hash('sha256', PostgresProvisioningConnection::json($claim + ['system_id' => $payload['cluster_system_id']]));
        $journal = $db->table(PostgresProvisioningConnection::LIFECYCLE)->where('key_hash', $key)->lockForUpdate()->first();
        if ($journal !== null) {
            if ($journal->status !== 'running' || !hash_equals($journal->intent_digest, $digest)) {
                throw new RuntimeException('Compensation retry does not match its original drop intent.');
            }

            return;
        }
        $db->table(PostgresProvisioningConnection::LIFECYCLE)->insert($claim + [
            'id' => UuidV7::generate(), 'key_hash' => $key, 'key_namespace' => 'provisioning-saga',
            'operation_key' => $saga->id.':'.$saga->attempt, 'input_digest' => $key, 'intent_digest' => $digest,
            'kind' => 'drop_unactivated', 'purpose_ref' => 'saga:drop_unactivated',
            'status' => 'running', 'attempt_generation' => 1, 'receipt_version' => 1, 'observed_effect' => 'none',
        ]);
    }

    public function recordDropCompletion(Connection $db, ProvisioningSaga $saga, object $resource): void
    {
        $journal = $db->table(PostgresProvisioningConnection::LIFECYCLE)->where('key_hash', self::dropKey($saga))
            ->where('incarnation', $resource->incarnation)->where('status', 'running')->lockForUpdate()->first();
        if ($journal === null) {
            throw new RuntimeException('Compensation lost its original drop intent.');
        }
        $effect = $journal->database_oid === null ? 'none' : 'dropped';
        $db->table(PostgresProvisioningConnection::LIFECYCLE)->where('id', $journal->id)
            ->update(['status' => 'succeeded', 'observed_effect' => $effect, 'receipt_version' => 2]);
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
            $catalog->lockSaga($db, $saga);
            $catalog->lockedUnactivatedAccount($db, $saga);
            self::assertGeneration($db, $resource->recovery_generation, lock: true);
            $changed = self::resourceQuery($db, $saga)->where('incarnation', $resource->incarnation)
                ->whereIn('status', ['provisioning', 'deleting'])->where('capacity_released', false)
                ->update(['status' => 'deleting']);
            if ($changed !== 1) {
                throw new RuntimeException('Cannot fence the provisioning claim against activation.');
            }
            $catalog->recordDropIntent($db, $saga, $resource, $payload);
            $catalog->update($db, $saga, ['payload_json' => PostgresProvisioningConnection::json($payload)]);
        });
    }

    /** @param array<string, mixed> $payload */
    public function completeRetryCleanup(PostgresProvisioningCatalog $catalog, ProvisioningSaga $saga, object $resource, array $payload): void
    {
        $db = $catalog->catalog();
        $db->transaction(static function () use ($db, $catalog, $saga, $resource, $payload): void {
            $catalog->lockSaga($db, $saga);
            $catalog->lockedUnactivatedAccount($db, $saga);
            $catalog->recordDropCompletion($db, $saga, $resource);
            $updated = self::resourceQuery($db, $saga)->where('incarnation', $resource->incarnation)
                ->where('status', 'deleting')->update(['incarnation' => UuidV7::generate(), 'status' => 'provisioning']);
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
        $db->transaction(static function () use ($db, $catalog, $saga, $resource, $payload): void {
            $catalog->lockSaga($db, $saga);
            $catalog->lockedUnactivatedAccount($db, $saga);
            if ($resource !== null) {
                $catalog->recordDropCompletion($db, $saga, $resource);
                $released = self::resourceQuery($db, $saga)->where('incarnation', $resource->incarnation)
                    ->where('capacity_released', false)->where('status', 'deleting')
                    ->update(['capacity_released' => true, 'status' => 'deleted', 'deleted_at' => $db->raw('pg_catalog.now()')]);
                if ($released !== 1 || $db->table(PostgresProvisioningConnection::CLUSTERS)->where('id', $resource->cluster_id)
                    ->where('database_count', '>', 0)->decrement('database_count') !== 1) {
                    throw new RuntimeException('Provisioning capacity release could not be accounted for.');
                }
            }
            $db->table(PostgresProvisioningConnection::ACCOUNTS)->where('id', $saga->accountId)->update(['status' => 'failed']);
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

    private static function dropKey(ProvisioningSaga $saga): string
    {
        return hash('sha256', 'provisioning-saga:drop:v1:'.$saga->id.':'.$saga->attempt);
    }
}
