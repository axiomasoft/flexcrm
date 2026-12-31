<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Repositories;

use DateTimeImmutable;
use FlexCMS\Kernel\Database\StateMachineSqlGuard;
use FlexCMS\Outbox\Writer\OutboxWriter;
use FlexCrm\Modules\Provisioning\Contracts\ProvisionedAccountReceipt;
use FlexCrm\Modules\Provisioning\Domain\ProvisioningSaga;
use FlexCrm\Modules\Provisioning\Domain\SagaState;
use Illuminate\Database\Connection;
use RuntimeException;

final readonly class PostgresAccountActivationRepository
{
    public function __construct(
        private PostgresProvisioningConnection $connection,
        private StateMachineSqlGuard $guard,
    ) {}

    public function activate(Connection $db, ProvisioningSaga $saga, object $resource, string $direct, string $pooler): bool
    {
        if ($db !== $this->connection->catalog() || $saga->leaseOwner === null
            || !in_array($saga->state, [SagaState::Verified, SagaState::Activated], true)) {
            throw new RuntimeException('Invalid activation connection or saga state.');
        }

        return $db->transaction(function () use ($db, $saga, $resource, $direct, $pooler): bool {
            $this->connection->lockSaga($db, $saga);
            $claim = PostgresDropJournalRepository::boundResource($db, $saga, $resource);
            $payload = $saga->payload;
            if ($saga->state === SagaState::Verified) {
                $account = $this->connection->lockedUnactivatedAccount($db, $saga);
                $company = $payload['primary_company_id'];
                $owner = $db->table('identity.cp_identities')->where('id', $account->owner_identity_id)
                    ->where('status', 'active')->whereNull('deleted_at')->sharedLock()->first(['id']);
                if ($owner === null) {
                    return $this->connection->advance($db, $saga, SagaState::Compensating, ['last_error_code' => 'owner_identity_unavailable']);
                }
                $update = $this->guard->runGuarded(
                    'provisioning.resource', [PostgresProvisioningConnection::RESOURCES],
                    fn (): int => $claim->where('status', 'provisioning')->update(['status' => 'active']), $db,
                );
                if ($update !== 1) {
                    throw new RuntimeException('The verified provisioning claim changed before activation.');
                }
                $db->table(PostgresProvisioningConnection::ROUTES)->upsert([[
                    'account_id' => $saga->accountId, 'cluster_id' => $resource->cluster_id,
                    'database_name' => $resource->database_name, 'incarnation' => $resource->incarnation,
                    'route_revision' => $resource->route_revision, 'recovery_generation' => $resource->recovery_generation,
                    'route_state' => 'active', 'pooler_dsn_ref' => $pooler, 'direct_dsn_ref' => $direct,
                    'updated_at' => $db->raw('pg_catalog.now()'),
                ]], ['account_id']);
                $db->table('identity.cp_identity_accounts')->insert([
                    'identity_id' => $owner->id, 'account_id' => $saga->accountId, 'is_owner' => true, 'last_company_id' => $company,
                ]);
                $activated = $this->guard->runGuarded(
                    'provisioning.account', [PostgresProvisioningConnection::ACCOUNTS],
                    fn (): ?object => $db->selectOne(<<<'SQL'
                        UPDATE provisioning.cp_accounts
                           SET status = 'active', activated_at = pg_catalog.now(), updated_at = pg_catalog.now()
                         WHERE id = ? AND tenant_resource_ref = ? AND status = 'provisioning'
                           AND activated_at IS NULL AND deleted_at IS NULL
                        RETURNING activated_at
                        SQL, [$saga->accountId, $resource->resource_ref], false),
                    $db,
                );
                if ($activated === null || !is_string($activated->activated_at ?? null)) {
                    throw new RuntimeException('Provisioning account was already activated or disappeared.');
                }
                $payload['receipt'] = [
                    'account_id' => $saga->accountId, 'account_hex' => str_replace('-', '', $saga->accountId),
                    'db_name' => $resource->database_name, 'cluster_id' => $resource->cluster_id,
                    'incarnation' => $resource->incarnation, 'recovery_generation' => $resource->recovery_generation,
                    'owner_identity_id' => $owner->id, 'primary_company_id' => $company, 'policy_epoch' => (int) $account->policy_epoch,
                    'activated_at' => ProvisionedAccountReceipt::utcTimestamp($activated->activated_at),
                ];
                $this->connection->advance($db, $saga, SagaState::Activated, [
                    'payload_json' => PostgresProvisioningConnection::json($payload),
                ]);
                $saga = new ProvisioningSaga($saga->id, $saga->accountId, SagaState::Activated, $saga->attempt, $saga->leaseOwner, $payload);
            } elseif ($claim->where('status', 'active')->sharedLock()->first(['id']) === null
                || ($payload['receipt']['account_id'] ?? null) !== $saga->accountId
                || ($payload['receipt']['incarnation'] ?? null) !== $resource->incarnation
                || ($payload['receipt']['cluster_id'] ?? null) !== $resource->cluster_id
                || ($payload['receipt']['db_name'] ?? null) !== $resource->database_name
                || ($payload['receipt']['recovery_generation'] ?? null) !== $resource->recovery_generation) {
                throw new RuntimeException('Activation receipt does not match the live provisioning claim.');
            }
            $this->publishActivation($db, $saga);

            return $this->connection->advance($db, $saga, SagaState::Completed, [
                'last_error_code' => null, 'completed_at' => $db->raw('pg_catalog.now()'),
            ]);
        });
    }

    private function publishActivation(Connection $db, ProvisioningSaga $saga): void
    {
        $payload = $saga->payload['receipt'];
        $writer = new OutboxWriter(schema: 'cp_integration', rejectFloats: true);
        $event = $writer->buildEnvelope(
            eventId: $saga->id, eventType: 'tenancy.account.activated', producerCell: 'central',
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
}
