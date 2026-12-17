<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Repositories;

use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexCrm\Modules\Provisioning\Domain\ProvisioningSaga;
use FlexCrm\Modules\Provisioning\Domain\SagaState;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use LogicException;
use RuntimeException;

final readonly class PostgresProvisioningConnection
{
    public const string SAGAS = 'provisioning.cp_provisioning_sagas';
    public const string ACCOUNTS = 'provisioning.cp_accounts';
    public const string RESOURCES = 'provisioning.tenant_pg_resources';
    public const string CONTROL = 'provisioning.tenant_pg_control';
    public const string ROUTES = 'provisioning.cp_control_routes';
    public const string LIFECYCLE = 'provisioning.tenant_pg_lifecycle_operations';
    public const string LIFECYCLE_OUTBOX = 'provisioning.tenant_pg_lifecycle_outbox';
    public const string CLUSTERS = 'provisioning.tenant_pg_clusters';
    public const string TEMPLATES = 'provisioning.tenant_pg_templates';

    public function __construct(
        private DatabaseManager $database,
        private StateMachineSqlGuard $guard,
    ) {}

    public function catalog(): Connection
    {
        $db = $this->database->connection('control_plane');
        if ($db->transactionLevel() !== 0 || $db->getPdo()->inTransaction()) {
            throw new RuntimeException('Provisioning requires a top-level central connection.');
        }
        $actual = $db->selectOne(
            "SELECT pg_catalog.current_database() AS name, current_user AS role, pg_catalog.current_setting('server_version_num')::integer / 10000 AS major",
            [], false,
        );
        if ($actual->name !== $db->getDatabaseName() || $actual->role !== $db->getConfig('username') || (int) $actual->major !== 19) {
            throw new RuntimeException('Central database or PostgreSQL major version mismatch.');
        }

        return $db;
    }

    public function inOpenTransaction(): bool
    {
        $db = $this->database->connection('control_plane');

        return $db->transactionLevel() !== 0 || $db->getPdo()->inTransaction();
    }

    public function lockedUnactivatedAccount(Connection $db, ProvisioningSaga $saga): object
    {
        $account = $db->table(self::ACCOUNTS)->where('id', $saga->accountId)->lockForUpdate()->first();
        ProvisioningSaga::assertUnactivated($account ?? throw new RuntimeException('Provisioning account disappeared.'));

        return $account;
    }

    public function owned(Connection $db, ProvisioningSaga $saga): Builder
    {
        return $db->table(self::SAGAS)->where('id', $saga->id)
            ->where('lease_owner', $saga->leaseOwner)->where('state', $saga->state->value)
            ->where('lease_expires_at', '>', $db->raw('pg_catalog.clock_timestamp()'));
    }

    public function lockSaga(Connection $db, ProvisioningSaga $saga): void
    {
        if ($this->owned($db, $saga)->lockForUpdate()->first(['id']) === null) {
            throw new RuntimeException('Provisioning saga lease was lost.');
        }
    }

    /** @param array<string, mixed> $changes */
    public function advance(Connection $db, ProvisioningSaga $saga, SagaState $next, array $changes = []): bool
    {
        if ($db !== $this->database->connection('control_plane') || $db->transactionLevel() < 1 || !$db->getPdo()->inTransaction()) {
            throw new LogicException('Saga transitions require an active control_plane transaction.');
        }
        $saga->assertTransition($next);
        if (array_key_exists('state', $changes)) {
            throw new LogicException('The saga transition determines its own state.');
        }
        if ($next->terminal()) {
            $cleanup = ['lease_expires_at' => null, 'lease_owner' => null, 'next_retry_at' => null];
            if (array_intersect_key($changes, $cleanup) !== []) {
                throw new LogicException('Cannot override terminal saga lease cleanup.');
            }
            $changes += $cleanup;
        }

        $this->guard->runGuarded('provisioning.saga', [self::SAGAS], function () use ($db, $saga, $next, $changes): void {
            $this->updateOwned($db, $saga, ['state' => $next->value] + $changes);
        }, $db);

        return !$next->terminal();
    }

    /** @param array<string, mixed> $changes */
    public function update(Connection $db, ProvisioningSaga $saga, array $changes): void
    {
        if (array_key_exists('state', $changes)) {
            throw new LogicException('A saga state change requires a transition.');
        }
        $this->updateOwned($db, $saga, $changes);
    }

    /** @param array<string, mixed> $changes */
    private function updateOwned(Connection $db, ProvisioningSaga $saga, array $changes): void
    {
        if ($saga->leaseOwner === null || $this->owned($db, $saga)->update($changes + ['updated_at' => $db->raw('pg_catalog.now()')]) !== 1) {
            throw new RuntimeException('Provisioning saga lease was lost.');
        }
    }

    /** @param array<string, mixed> $payload */
    public static function json(array $payload): string
    {
        return json_encode($payload, JSON_THROW_ON_ERROR);
    }
}
