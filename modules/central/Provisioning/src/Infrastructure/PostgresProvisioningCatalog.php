<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure;

use FlexCrm\Modules\Provisioning\Application\Ports\ProvisionAccountStore;
use FlexCrm\Modules\Provisioning\Application\Ports\SagaLeaseStore;
use FlexCrm\Modules\Provisioning\Contracts\ProvisionAccountCommand;
use FlexCrm\Modules\Provisioning\Contracts\ProvisionedAccountReceipt;
use FlexCrm\Modules\Provisioning\Domain\ProvisioningSaga;
use FlexCrm\Modules\Provisioning\Domain\SagaState;
use FlexCrm\Modules\Provisioning\Infrastructure\Repositories\PostgresAccountActivationRepository;
use FlexCrm\Modules\Provisioning\Infrastructure\Repositories\PostgresDropJournalRepository;
use FlexCrm\Modules\Provisioning\Infrastructure\Repositories\PostgresProvisioningConnection;
use FlexCrm\Modules\Provisioning\Infrastructure\Repositories\PostgresSagaAdmissionRepository;
use FlexCrm\Modules\Provisioning\Infrastructure\Repositories\PostgresSagaLeaseRepository;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;

final readonly class PostgresProvisioningCatalog implements ProvisionAccountStore, SagaLeaseStore
{
    public const string SAGAS = PostgresProvisioningConnection::SAGAS;
    public const string ACCOUNTS = PostgresProvisioningConnection::ACCOUNTS;
    public const string RESOURCES = PostgresProvisioningConnection::RESOURCES;

    private PostgresProvisioningConnection $connection;
    private PostgresSagaAdmissionRepository $admissions;
    private PostgresSagaLeaseRepository $leases;
    private PostgresAccountActivationRepository $activations;
    private PostgresDropJournalRepository $dropJournal;

    public function __construct(
        DatabaseManager $database,
        ?PostgresProvisioningConnection $connection = null,
        ?PostgresSagaAdmissionRepository $admissions = null,
        ?PostgresSagaLeaseRepository $leases = null,
        ?PostgresAccountActivationRepository $activations = null,
        ?PostgresDropJournalRepository $dropJournal = null,
    ) {
        $this->connection = $connection ?? new PostgresProvisioningConnection($database);
        $this->admissions = $admissions ?? new PostgresSagaAdmissionRepository($this->connection);
        $this->leases = $leases ?? new PostgresSagaLeaseRepository($this->connection);
        $this->activations = $activations ?? new PostgresAccountActivationRepository($this->connection);
        $this->dropJournal = $dropJournal ?? new PostgresDropJournalRepository();
    }

    public function admit(ProvisionAccountCommand $command, string $traceparent): ProvisionedAccountReceipt
    {
        return $this->admissions->admit($command, $traceparent);
    }

    public function status(string $id): ProvisionedAccountReceipt
    {
        return $this->admissions->status($id);
    }

    public function catalog(): Connection
    {
        return $this->connection->catalog();
    }

    public function activate(Connection $db, ProvisioningSaga $saga, object $resource, string $direct, string $pooler): bool
    {
        return $this->activations->activate($db, $saga, $resource, $direct, $pooler);
    }

    public function lockedUnactivatedAccount(Connection $db, ProvisioningSaga $saga): object
    {
        return $this->connection->lockedUnactivatedAccount($db, $saga);
    }

    public function lockSaga(Connection $db, ProvisioningSaga $saga): void
    {
        $this->connection->lockSaga($db, $saga);
    }

    /** @param array<string, mixed> $changes */
    public function advance(Connection $db, ProvisioningSaga $saga, SagaState $next, array $changes = []): bool
    {
        return $this->connection->advance($db, $saga, $next, $changes);
    }

    /** @param array<string, mixed> $changes */
    public function update(Connection $db, ProvisioningSaga $saga, array $changes): void
    {
        $this->connection->update($db, $saga, $changes);
    }

    /** @param array<string, mixed> $payload */
    public function recordDropIntent(Connection $db, ProvisioningSaga $saga, object $resource, array $payload): void
    {
        $this->dropJournal->recordDropIntent($db, $saga, $resource, $payload);
    }

    public function recordDropCompletion(Connection $db, ProvisioningSaga $saga, object $resource): void
    {
        $this->dropJournal->recordDropCompletion($db, $saga, $resource);
    }

    public function claim(?string $id): ?ProvisioningSaga { return $this->leases->claim($id); }
    public function refresh(string $id): ?ProvisioningSaga { return $this->leases->refresh($id); }
    public function alert(ProvisioningSaga $saga): void { $this->leases->alert($saga); }
    public function defer(string $id, string $lease): void { $this->leases->defer($id, $lease); }
    public function release(string $id, string $lease): void { $this->leases->release($id, $lease); }
}
