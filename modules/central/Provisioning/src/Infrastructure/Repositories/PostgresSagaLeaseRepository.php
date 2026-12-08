<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Repositories;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Provisioning\Application\Ports\SagaLeaseStore;
use FlexCrm\Modules\Provisioning\Domain\ProvisioningSaga;
use FlexCrm\Modules\Provisioning\Domain\SagaState;

final readonly class PostgresSagaLeaseRepository implements SagaLeaseStore
{
    public function __construct(private PostgresProvisioningConnection $connection) {}

    public function claim(?string $id): ?ProvisioningSaga
    {
        $db = $this->connection->catalog();
        $lease = UuidV7::generate();

        return $db->transaction(static function () use ($db, $lease, $id): ?ProvisioningSaga {
            $now = $db->raw('pg_catalog.clock_timestamp()');
            $query = $db->table(PostgresProvisioningConnection::SAGAS)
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
            $db->table(PostgresProvisioningConnection::SAGAS)->where('id', $row->id)->update([
                'lease_owner' => $lease, 'next_retry_at' => null,
                'lease_expires_at' => $db->raw('pg_catalog.clock_timestamp() + pg_catalog.make_interval(secs => '.ProvisioningSaga::LEASE_SECONDS.')'),
            ]);
            $row->lease_owner = $lease;

            return ProvisioningSaga::fromRow($row);
        });
    }

    public function refresh(string $id): ?ProvisioningSaga
    {
        $row = $this->connection->catalog()->table(PostgresProvisioningConnection::SAGAS)->useWritePdo()->where('id', $id)->first();

        return $row === null ? null : ProvisioningSaga::fromRow($row);
    }

    public function alert(ProvisioningSaga $saga): void
    {
        $db = $this->connection->catalog();
        $this->connection->update($db, $saga, ['alerted_at' => $db->raw('pg_catalog.now()')]);
    }

    public function defer(string $id, string $lease): void
    {
        $db = $this->connection->catalog();
        $db->table(PostgresProvisioningConnection::SAGAS)->where('id', $id)->where('lease_owner', $lease)
            ->where('lease_expires_at', '>', $db->raw('pg_catalog.clock_timestamp()'))->update([
                'next_retry_at' => $db->raw('pg_catalog.clock_timestamp() + pg_catalog.make_interval(secs => '.ProvisioningSaga::HEARTBEAT_SECONDS.')'),
                'last_error_code' => $db->raw("COALESCE(last_error_code, 'provisioning_step_unavailable')"),
            ]);
    }

    public function release(string $id, string $lease): void
    {
        $db = $this->connection->catalog();
        $db->table(PostgresProvisioningConnection::SAGAS)->where('id', $id)->where('lease_owner', $lease)
            ->update(['lease_owner' => null, 'lease_expires_at' => $db->raw('pg_catalog.clock_timestamp()')]);
    }
}
