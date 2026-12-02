<?php

declare(strict_types=1);

namespace FlexChassis\Wire\Tests\Integration;

use FlexChassis\Wire\Server\AuthorizerInterface;
use FlexChassis\Wire\Server\AuthzSnapshot;
use FlexChassis\Wire\Server\EpochFenceReaderInterface;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Server\WireCommandStore;
use FlexChassis\Wire\Server\WireKernel;
use FlexChassis\Wire\Tests\Support\WireFixture as F;
use FlexChassis\Wire\WireResult;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\PostgresConnection;
use PDO;
use PHPUnit\Framework\TestCase;
use stdClass;

final class WireConcurrencyIdempotencyTest extends TestCase
{
    public function testTryLockFailsFastAndIdenticalLockIsIndependentInAnotherTenantDatabase(): void
    {
        $admin = self::admin();
        $dbA = 'wire_a_'.bin2hex(random_bytes(6));
        $dbB = 'wire_b_'.bin2hex(random_bytes(6));
        $created = [];

        try {
            foreach ([$dbA, $dbB] as $database) {
                $admin->exec('CREATE DATABASE '.$database);
                $created[] = $database;
            }

            $fixture = new F();
            $store = new WireCommandStore('integration', 'test_wire_commands', false);
            $first = self::postgres($dbA);
            $second = self::postgres($dbB);
            $lockHolder = self::postgres($dbA);
            self::initialize($first, $store);
            self::initialize($second, $store);

            $operation = F::operation();
            $reqA = $fixture->request();
            $reqB = $fixture->request(context: $fixture->context(['account_id' => F::ACCOUNT_2]));
            $callA = $fixture->protocol()->verifyRequest($reqA, $operation);
            $callB = $fixture->protocol()->verifyRequest($reqB, $operation);
            self::assertSame($store->lockKey($callA), $store->lockKey($callB));
            $lockHolder->beginTransaction();
            $store->tryLock($lockHolder, $callA);

            $authz = $this->createStub(AuthorizerInterface::class);
            $authz->method('authorize')->willReturn(new AuthzSnapshot(42, 3, 17, 5));
            $fence = $this->createStub(EpochFenceReaderInterface::class);
            $kernelA = new WireKernel($fixture->protocol(), $first, $store, $authz, $fence, F::scope(...));
            $kernelB = new WireKernel($fixture->protocol(), $second, $store, $authz, $fence, F::scope(...));
            $handler = static function (WireCall $call, ConnectionInterface $db): WireResult {
                $db->insert('INSERT INTO public.wire_effects (label) VALUES (?)', [$call->operationId]);

                return WireResult::applied($call->payload(), 202, 4);
            };
            $started = (int) hrtime(true);
            $busy = $kernelA->handle($reqA, $operation, $handler);
            self::assertLessThan(500_000_000, (int) hrtime(true) - $started);
            self::assertSame(409, $busy->status);
            self::assertSame('1', $busy->headers['Retry-After'] ?? null);
            $sender = $fixture->protocol(F::CALLER_CELL);
            self::assertSame('command_in_progress', $sender->verifyResponse($reqA, F::TARGET_CELL, $busy)->result->problem->error_code ?? null);
            self::assertSame(0, self::countRows($first, 'integration.test_wire_commands'));
            self::assertSame(0, self::countRows($first, 'public.wire_effects'));

            $isolated = $kernelB->handle($reqB, $operation, $handler);
            self::assertSame(202, $isolated->status);
            self::assertFalse($sender->verifyResponse($reqB, F::TARGET_CELL, $isolated)->replayed);
            self::assertSame(1, $lockHolder->transactionLevel());
            self::assertSame(1, self::countRows($second, 'integration.test_wire_commands'));

            $lockHolder->rollBack();
            $applied = $kernelA->handle($reqA, $operation, $handler);
            self::assertSame(202, $applied->status);
            $replay = $kernelA->handle($reqA, $operation, $handler);
            self::assertTrue($sender->verifyResponse($reqA, F::TARGET_CELL, $replay)->replayed);
            self::assertSame(1, self::countRows($first, 'integration.test_wire_commands'));
            self::assertSame(1, self::countRows($first, 'public.wire_effects'));
        } finally {
            unset($kernelA, $kernelB, $first, $second, $lockHolder);
            foreach ($created as $database) {
                $admin->exec('DROP DATABASE '.$database.' WITH (FORCE)');
            }
        }
    }

    public function testRealEpochFenceDriftRollsBackBeforeHandlerAndRetriesOnce(): void
    {
        $admin = self::admin();
        $database = 'wire_fence_'.bin2hex(random_bytes(6));
        $admin->exec('CREATE DATABASE '.$database);
        try {
            $db = self::postgres($database);
            $store = new WireCommandStore('integration', 'test_wire_commands', false);
            self::initialize($db, $store);
            $db->unprepared(<<<'SQL'
                CREATE SCHEMA access;
                CREATE TABLE access.acc_epoch_fence (singleton boolean PRIMARY KEY, policy_epoch bigint NOT NULL);
                INSERT INTO access.acc_epoch_fence VALUES (true, 42);
                CREATE FUNCTION access.verify_epoch_fence_v1(
                    text, uuid, text, text, uuid, bigint, bigint, bigint
                ) RETURNS void
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp
                AS $$
                BEGIN
                    IF (SELECT policy_epoch FROM access.acc_epoch_fence WHERE singleton FOR SHARE) IS DISTINCT FROM $6 THEN
                        RAISE EXCEPTION USING ERRCODE = 'P0001', MESSAGE = 'stale_authz_fence';
                    END IF;
                END;
                $$;
                SQL);

            $f = new F();
            $authorizer = $this->createMock(AuthorizerInterface::class);
            $authorizer->expects(self::exactly(2))->method('authorize')->willReturnCallback(
                static function () use ($db): AuthzSnapshot {
                    self::assertSame(0, $db->transactionLevel());
                    $row = $db->selectOne('SELECT policy_epoch FROM access.acc_epoch_fence');
                    self::assertInstanceOf(stdClass::class, $row);
                    $epoch = $row->policy_epoch;
                    self::assertIsInt($epoch);
                    if ($epoch === 42) {
                        $db->update('UPDATE access.acc_epoch_fence SET policy_epoch = 43 WHERE singleton');
                    }

                    return new AuthzSnapshot($epoch, 3, 17, 5);
                },
            );
            $fence = $this->createMock(EpochFenceReaderInterface::class);
            $fence->expects(self::exactly(2))->method('assertCurrent')->willReturnCallback(
                static function (ConnectionInterface $tx, WireCall $call, AuthzSnapshot $snapshot) use ($db): void {
                    self::assertSame($db, $tx);
                    self::assertSame(1, $tx->transactionLevel());
                    $tx->selectOne(
                        'SELECT access.verify_epoch_fence_v1(?, CAST(? AS uuid), ?, ?, CAST(? AS uuid), ?, ?, ?)',
                        ['user', $call->context->actorId, 'test-session', 'wire', $call->context->activeRoleId,
                            $snapshot->policyEpoch, $snapshot->accessEpoch, $snapshot->orgEpoch],
                        false,
                    );
                },
            );
            $kernel = new WireKernel($f->protocol(), $db, $store, $authorizer, $fence, F::scope(...));
            $response = $kernel->handle(
                $f->request(), F::operation(),
                static function (WireCall $call, ConnectionInterface $tx): WireResult {
                    $tx->insert('INSERT INTO public.wire_effects (label) VALUES (?)', [$call->operationId]);

                    return WireResult::applied();
                },
            );
            self::assertSame(200, $response->status);
            self::assertSame(1, self::countRows($db, 'public.wire_effects'));
            self::assertSame(1, self::countRows($db, 'integration.test_wire_commands'));
        } finally {
            unset($db, $kernel);
            $admin->exec('DROP DATABASE '.$database.' WITH (FORCE)');
        }
    }

    public function testForcedRlsHidesCommandRowsOutsideTheBoundAccount(): void
    {
        $admin = self::admin();
        $database = 'wire_rls_'.bin2hex(random_bytes(6));
        $role = $database.'_runtime';
        $admin->exec('CREATE ROLE '.$role.' NOLOGIN NOSUPERUSER NOBYPASSRLS');
        try {
            $admin->exec('CREATE DATABASE '.$database);
            try {
                $db = self::postgres($database);
                $store = new WireCommandStore('integration', 'test_wire_commands', true);
                self::initialize($db, $store);
                $db->getPdo()->exec('GRANT USAGE ON SCHEMA integration TO '.$role);
                $db->getPdo()->exec('GRANT SELECT, INSERT, UPDATE ON integration.test_wire_commands TO '.$role);
                $db->getPdo()->exec('SET ROLE '.$role);
                $fixture = new F();
                $authz = $this->createStub(AuthorizerInterface::class);
                $authz->method('authorize')->willReturn(new AuthzSnapshot(42, 0, 0, 0));
                $protocol = $fixture->protocol(F::CONTROL_CELL);
                $kernel = new WireKernel(
                    $protocol, $db, $store, $authz, $this->createStub(EpochFenceReaderInterface::class), F::scope(...),
                );
                $operation = F::operation(accountLevel: true);
                $context = $fixture->context([
                    'audience_cell' => F::CONTROL_CELL, 'scope_mode' => 'system',
                    'scope_id' => null, 'active_role_id' => null, 'active_role_slug' => null,
                ], true);
                $request = $fixture->request(context: $context, operation: $operation);
                $handler = static fn (): WireResult => WireResult::applied();
                self::assertSame(200, $kernel->handle($request, $operation, $handler)->status);
                self::assertSame(0, self::countRows($db, 'integration.test_wire_commands'));
                $db->beginTransaction();
                $db->statement("SET LOCAL wire_test.account_id = '".F::ACCOUNT_2."'");
                self::assertSame(0, self::countRows($db, 'integration.test_wire_commands'));
                $db->statement("SET LOCAL wire_test.account_id = '".F::ACCOUNT."'");
                self::assertSame(1, self::countRows($db, 'integration.test_wire_commands'));
                $db->rollBack();
            } finally {
                unset($db, $kernel);
                $admin->exec('DROP DATABASE '.$database.' WITH (FORCE)');
            }
        } finally {
            $admin->exec('DROP ROLE '.$role);
        }
    }

    private static function admin(): PDO
    {
        $pdo = self::connect(self::dsn());
        $version = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
        self::assertIsString($version);
        self::assertGreaterThanOrEqual(19, (int) $version, 'Wire integration tests require PostgreSQL 19.');

        return $pdo;
    }

    private static function postgres(string $database): PostgresConnection
    {
        $dsn = self::dsn();
        $dsn = preg_replace('/(^pgsql:|;)\s*dbname\s*=\s*[^;]*/i', '$1dbname='.$database, $dsn, -1, $replacements);
        self::assertIsString($dsn);

        return new PostgresConnection(self::connect($replacements === 0 ? $dsn.';dbname='.$database : $dsn));
    }

    private static function dsn(): string
    {
        $dsn = getenv('PG_DSN');
        self::assertIsString($dsn, 'Set PG_DSN to a PostgreSQL 19 administration database for the integration suite.');
        self::assertStringStartsWith('pgsql:', $dsn);

        return $dsn;
    }

    private static function connect(string $dsn): PDO
    {
        $user = getenv('PG_USER');
        $password = getenv('PG_PASSWORD');

        return new PDO($dsn, $user === false ? null : $user, $password === false ? null : $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
    }

    private static function initialize(PostgresConnection $db, WireCommandStore $store): void
    {
        $db->unprepared(<<<'SQL'
            CREATE SCHEMA integration;
            CREATE TABLE public.tenant_binding (
                singleton boolean PRIMARY KEY CHECK (singleton),
                protocol text NOT NULL,
                owner_id text NOT NULL,
                resource_ref text NOT NULL,
                incarnation text NOT NULL,
                recovery_generation text NOT NULL
            );
            CREATE TABLE public.wire_effects (label text);
            SQL);
        $db->insert(
            'INSERT INTO public.tenant_binding VALUES (true, ?, ?, ?, ?, ?)',
            ['tenant.binding/1', 'tenant-postgres', 'pg:wire-test', F::INCARNATION, 'test-generation'],
        );
        $db->getPdo()->exec($store->schemaSql('wire_test.account_id'));
    }

    private static function countRows(PostgresConnection $db, string $table): int
    {
        $row = $db->selectOne('SELECT count(*) AS count FROM '.$table);
        self::assertInstanceOf(stdClass::class, $row);
        $count = $row->count;
        self::assertIsInt($count);

        return $count;
    }
}
