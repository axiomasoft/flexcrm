<?php

declare(strict_types=1);

namespace FlexChassis\Runtime;

use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use Illuminate\Database\Connection;
use PDO;
use RuntimeException;
use WeakMap;

final class SqlGuardChain
{
    /** @var WeakMap<Connection, true> */
    private WeakMap $attached;

    /** @var WeakMap<PDO, string> */
    private WeakMap $verified;

    /** @var array<string, array<string, list<string>>> */
    private array $stateTables = [];

    public function __construct(
        private readonly ScopeAncestrySqlGuard $ancestry,
        private readonly StateMachineSqlGuard $stateMachine,
        private readonly TenantSqlGuard $tenant,
    ) {
        $this->attached = new WeakMap();
        $this->verified = new WeakMap();
    }

    /** @param list<string> $columns */
    public function protectState(string $connection, string $table, array $columns): void
    {
        $this->stateTables[$connection][$table] = $columns;
    }

    public function attach(Connection $connection): void
    {
        if ($connection->getDriverName() !== 'pgsql' || isset($this->attached[$connection])) {
            return;
        }
        $this->attached[$connection] = true;
        $connection->beforeExecuting(function (string $sql, array $bindings, Connection $db): void {
            if ($db->pretending()) {
                return;
            }
            $this->verify($db);
            $tokens = SqlTokens::read($sql);
            $targets = $this->tenant->targets($db, $tokens);
            $context = $targets === [] ? null : $this->tenant->context($db);
            if ($context !== null) {
                $this->ancestry->assertAllowed($context);
            }
            $this->stateMachine->assertQueryAllowed(implode(' ', $tokens), $db, $this->stateTables[$db->getName() ?? ''] ?? []);
            if ($context !== null) {
                $this->tenant->assertAllowed($db, $context, $targets);
            }
        });
    }

    private function verify(Connection $db): void
    {
        $database = $db->getDatabaseName();
        $username = $db->getConfig('username');
        if ($database === '' || !is_string($username) || $username === '') {
            throw new RuntimeException('A named PostgreSQL database and explicit login role are required.');
        }
        $pdos = [$db->getPdo()];
        if ($db->getRawReadPdo() !== null) {
            $pdos[] = $db->getReadPdo();
        }
        foreach ($pdos as $pdo) {
            $identity = $database."\0".$username;
            if (($this->verified[$pdo] ?? null) !== $identity) {
                $restricted = str_ends_with($username, '_runtime') || str_ends_with($username, '_worker');
                PostgresIdentity::verify($pdo, $database, $username, $restricted);
                $this->verified[$pdo] = $identity;
            }
        }
    }
}
