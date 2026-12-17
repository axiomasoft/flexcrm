<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Repositories;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Provisioning\Application\Ports\ClusterPlacementRepository;
use FlexCrm\Modules\Provisioning\Contracts\ProvisionAccountCommand;
use FlexCrm\Modules\Provisioning\Domain\ProvisioningSaga;
use FlexCrm\Modules\Provisioning\Domain\SagaState;
use FlexCrm\Modules\Provisioning\Infrastructure\PostgresProvisioningCatalog;
use FlexCrm\Modules\Provisioning\Infrastructure\TenantDatabaseCloner;
use Illuminate\Contracts\Config\Repository;
use RuntimeException;
use Tenant\Postgres\Contracts\Lifecycle\RecoveryAnchor;

final readonly class PostgresClusterPlacementRepository implements ClusterPlacementRepository
{
    public function __construct(
        private PostgresProvisioningCatalog $catalog,
        private PostgresProvisioningConnection $connection,
        private PostgresDropJournalRepository $dropJournal,
        private TenantDatabaseCloner $databases,
        private RecoveryAnchor $anchor,
        private Repository $config,
    ) {}

    public function renewLease(ProvisioningSaga $saga): void
    {
        $db = $this->catalog->catalog();
        $this->catalog->update($db, $saga, [
            'lease_expires_at' => $db->raw('pg_catalog.clock_timestamp() + pg_catalog.make_interval(secs => '.ProvisioningSaga::LEASE_SECONDS.')'),
        ]);
    }

    public function advanceSaga(ProvisioningSaga $saga, SagaState $next, array $changes = []): bool
    {
        $db = $this->catalog->catalog();

        return $db->transaction(fn (): bool => $this->catalog->advance($db, $saga, $next, $changes));
    }

    public function savePayload(ProvisioningSaga $saga, array $payload): void
    {
        $this->catalog->update($this->catalog->catalog(), $saga, [
            'payload_json' => PostgresProvisioningConnection::json($payload),
        ]);
    }

    public function verifiedRecoveryGeneration(?string $expected = null): string
    {
        $db = $this->catalog->catalog();
        $generation = $this->anchor->generation();
        if (preg_match('/\A[a-f0-9]{32}\z/', $generation) !== 1 || ($expected !== null && $expected !== $generation)) {
            throw new RuntimeException('Independent recovery anchor does not match the provisioning generation.');
        }
        PostgresDropJournalRepository::assertGeneration($db, $generation);

        return $generation;
    }

    public function preferredClusterId(?string $regionHint): ?string
    {
        if ($regionHint === null) {
            return null;
        }
        $preferred = $this->config->get('provisioning.regions.'.$regionHint);

        return is_string($preferred) ? $preferred : null;
    }

    public function databaseNameFor(ProvisioningSaga $saga, ProvisionAccountCommand $command): string
    {
        $hex = str_replace('-', '', $saga->accountId);

        return $command->isSimResource
            ? 'acc_'.substr($hex, 0, 16).'_sim_'.TenantDatabaseCloner::simulationRunId()
            : 'acc_'.$hex;
    }

    public function claimClusterCapacity(
        ProvisioningSaga $saga,
        ProvisionAccountCommand $command,
        string $generation,
        ?string $preferredClusterId,
        string $databaseName,
    ): bool {
        $db = $this->catalog->catalog();

        return $db->transaction(function () use ($db, $saga, $command, $generation, $preferredClusterId, $databaseName): bool {
            $this->catalog->lockSaga($db, $saga);
            PostgresDropJournalRepository::assertGeneration($db, $generation, lock: true);
            $eligible = $db->table(PostgresProvisioningConnection::CLUSTERS.' as c')
                ->join(PostgresProvisioningConnection::TEMPLATES.' as t', 't.version', '=', 'c.template_version')
                ->where('c.status', 'active')->where('t.status', 'ready')
                ->where('c.database_count', '<', 420)->whereColumn('c.database_count', '<', 'c.capacity');
            $candidates = clone $eligible;
            if ($preferredClusterId !== null) {
                $candidates->orderByRaw('CASE WHEN c.id::text = ? THEN 0 ELSE 1 END', [$preferredClusterId]);
            }
            $cluster = $candidates->orderBy('c.database_count')->orderBy('c.id')
                ->lock('FOR UPDATE OF c SKIP LOCKED')->first(['c.id', 'c.template_version', 't.id as template_id']);
            if ($cluster === null) {
                if ($eligible->exists()) {
                    throw new RuntimeException('Eligible cluster capacity is currently locked.');
                }

                return $this->catalog->advance($db, $saga, SagaState::Compensating, ['last_error_code' => 'cluster_capacity_exhausted']);
            }
            $db->table(PostgresProvisioningConnection::RESOURCES)->insert([
                'id' => UuidV7::generate(), 'resource_ref' => 'account:'.$saga->accountId, 'cluster_id' => $cluster->id,
                'template_version' => (int) $cluster->template_version, 'database_name' => $databaseName,
                'signup_key' => hash('sha256', $command->signupKey), 'signup_request_digest' => substr($command->inputHash, -64),
                'signup_cluster_id' => $cluster->id, 'signup_template_id' => $cluster->template_id,
                'incarnation' => UuidV7::generate(), 'route_revision' => UuidV7::generate(),
                'recovery_generation' => $generation, 'status' => 'provisioning', 'capacity_released' => false,
            ]);
            $db->table(PostgresProvisioningConnection::CLUSTERS)->where('id', $cluster->id)->increment('database_count');

            return $this->catalog->advance($db, $saga, SagaState::ClusterSelected, [
                'cluster_id' => $cluster->id, 'template_version' => $cluster->template_version, 'database_name' => $databaseName,
            ]);
        });
    }

    public function findResource(ProvisioningSaga $saga): ?object
    {
        return PostgresDropJournalRepository::resourceQuery($this->catalog->catalog(), $saga)->useWritePdo()->first();
    }

    public function findReadyTemplate(string $templateId, int $version): ?object
    {
        return $this->catalog->catalog()->table(PostgresProvisioningConnection::TEMPLATES)->useWritePdo()
            ->where('id', $templateId)->where('version', $version)->where('status', 'ready')->first();
    }

    public function assertDropFence(ProvisioningSaga $saga, ?object $resource, bool $requireDeleting = false): object
    {
        $db = $this->catalog->catalog();
        $this->renewLease($saga);
        $account = $db->table(PostgresProvisioningConnection::ACCOUNTS)->useWritePdo()->where('id', $saga->accountId)->first();
        if ($account === null) {
            throw new RuntimeException('Provisioning account disappeared.');
        }
        ProvisioningSaga::assertUnactivated($account);
        if (!in_array($saga->state, [SagaState::Compensating, SagaState::RetryCleanup], true)) {
            throw new RuntimeException('Saga has no committed drop intent.');
        }
        if ($resource !== null) {
            $live = PostgresDropJournalRepository::resourceQuery($db, $saga)->useWritePdo()->first();
            $eligible = $requireDeleting ? ['deleting'] : ['provisioning', 'deleting'];
            if ($live === null || !in_array($live->status, $eligible, true) || $live->capacity_released
                || $live->incarnation !== $resource->incarnation || $live->database_name !== $resource->database_name
                || $live->cluster_id !== $resource->cluster_id || $live->recovery_generation !== $resource->recovery_generation) {
                throw new RuntimeException('Original provisioning claim changed before compensation.');
            }
            PostgresDropJournalRepository::assertGeneration($db, $live->recovery_generation);
        }

        return $account;
    }

    public function beginPhysicalDrop(ProvisioningSaga $saga, object $resource, array $payload): void
    {
        $this->dropJournal->beginPhysicalDrop($this->catalog, $saga, $resource, $payload);
    }

    public function completeRetryCleanup(ProvisioningSaga $saga, object $resource, array $payload): void
    {
        $this->dropJournal->completeRetryCleanup($this->catalog, $saga, $resource, $payload);
    }

    public function completeCompensation(ProvisioningSaga $saga, ?object $resource, array $payload): void
    {
        $this->dropJournal->completeCompensation($this->catalog, $saga, $resource, $payload);
    }

    public function routeRef(string $clusterId, string $kind): string
    {
        return $this->databases->routeRef($clusterId, $kind);
    }

    public function activateAccount(ProvisioningSaga $saga, object $resource, string $directRef, string $poolerRef): bool
    {
        return $this->catalog->activate($this->catalog->catalog(), $saga, $resource, $directRef, $poolerRef);
    }

    public function inOpenTransaction(): bool
    {
        return $this->connection->inOpenTransaction();
    }
}
