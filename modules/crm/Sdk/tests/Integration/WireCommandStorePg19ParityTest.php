<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Tests\Integration;

use Flex\Kernel\Json\DuplicateJsonKeyException;
use Flex\Kernel\Json\JcsCanonicalizer;
use Flex\Kernel\Json\JcsDigest;
use Flex\Wire\Server\WireCall;
use Flex\Wire\Server\WireCommandStore;
use Flex\Wire\Server\WireReplayRace;
use Flex\Wire\Signing\WireContext;
use Flex\Wire\Signing\WireHeaderConfig;
use Flex\Wire\WireError;
use Flex\Wire\WireOperation;
use Flex\Wire\WireResult;
use Illuminate\Database\PostgresConnection;
use PDO;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * J06 PostgreSQL 19 parity test for the unified portable PG 17+ WireCommandStore path.
 */
final class WireCommandStorePg19ParityTest extends TestCase
{
    private ?PDO $pdo = null;

    private ?PostgresConnection $db = null;

    private string $schema = '';

    protected function setUp(): void
    {
        $host = getenv('DB_HOST') ?: getenv('PG_TEST_HOST') ?: '127.0.0.1';
        $port = getenv('DB_PORT') ?: getenv('PG_TEST_PORT') ?: '5432';
        $database = getenv('DB_DATABASE') ?: 'postgres';
        $username = getenv('DB_USERNAME') ?: getenv('PG_TEST_ADMIN_USER') ?: 'postgres';
        $password = getenv('DB_PASSWORD') ?: '';
        if ($password === '' && getenv('PG_TEST_ADMIN_PASSWORD')) {
            $password = (string) getenv('PG_TEST_ADMIN_PASSWORD');
        }
        $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', $host, $port, $database);
        $this->pdo = new PDO($dsn, $username, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        $major = intdiv((int) $this->pdo->query('SHOW server_version_num')->fetchColumn(), 10000);
        self::assertSame(19, $major, 'J06 FlexCRM parity test requires PostgreSQL 19.');

        $this->schema = 'j06_wire_'.bin2hex(random_bytes(4));
        $this->pdo->exec(sprintf('CREATE SCHEMA "%s"', $this->schema));
        $this->db = new PostgresConnection($this->pdo, $database);
        $store = new WireCommandStore($this->schema, 'j06_wire_commands', sharedControlDatabase: true, retentionSeconds: 60);
        $this->db->unprepared($store->schemaSql('app.account_id'));
    }

    protected function tearDown(): void
    {
        if ($this->pdo !== null && $this->schema !== '') {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->pdo->exec(sprintf('DROP SCHEMA IF EXISTS "%s" CASCADE', $this->schema));
        }
    }

    public function testSixCaseWireCommandStoreParityOnPg19(): void
    {
        self::assertNotNull($this->db);
        $store = new WireCommandStore($this->schema, 'j06_wire_commands', sharedControlDatabase: true, retentionSeconds: 60);
        $jcs = new JcsCanonicalizer();

        $accountId = '0194f3a0-0002-7000-8000-000000000003';
        $scopeId = '0194f3a0-0005-7000-8000-000000000006';
        $otherScopeId = '0194f3a0-0005-7000-8000-000000000099';
        $headers = new WireHeaderConfig('FlexCrm', 'crm', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central');
        $op = new WireOperation('crm.j06.echo', 'POST', '/internal/v1/crm/j06/echo', mutation: true, accountLevel: false);

        $makeCall = static function (string $jsonPayload, string $sid, string $key = 'j06-key-1') use ($accountId, $scopeId, $headers, $op, $jcs): WireCall {
            $canonical = $jcs->canonicalize($jsonPayload);
            $ctx = WireContext::fromClaims([
                'account_id' => $accountId,
                'incarnation' => '0194f3a0-0003-7000-8000-000000000004',
                'scope_id' => $sid,
                'scope_mode' => 'scoped',
                'actor_id' => '0194f3a0-0004-7000-8000-000000000005',
                'active_role_id' => '0194f3a0-0006-7000-8000-000000000007',
                'active_role_slug' => 'admin',
                'role_revision' => 1,
                'policy_epoch' => 1,
                'access_epoch' => 1,
                'org_epoch' => 1,
                'issuer_cell' => 'central',
                'audience_cell' => 'crm',
                'issued_at_unix_ms' => 1_795_975_200_000,
                'nonce' => '0000000000000001',
                'hop_count' => 0,
            ], $headers, false);

            return new WireCall(
                operation: $op,
                operationId: '0194f3a1-1000-7000-8000-000000000101',
                idempotencyKey: $key,
                context: $ctx,
                inputHash: JcsDigest::ofCanonical($canonical),
                admittedBudgetMs: 5000,
                deadline: \Flex\Wire\Client\WireDeadlineBudget::start(5000),
                traceparent: '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
                signatureHmacSha256: hash_hmac('sha256', $canonical, 'j06-secret'),
                canonicalPayload: $canonical,
            );
        };

        $payload = new stdClass();
        $payload->ok = true;
        $initial = WireResult::applied($payload, 200, 7);

        // Case 1: First remember() commits cleanly inside a single read-committed root transaction.
        $this->db->transaction(static function (PostgresConnection $tx) use ($store, $makeCall, $accountId, $scopeId, $initial): void {
            $tx->selectOne("SELECT set_config('app.account_id', ?, true)", [$accountId]);
            $call = $makeCall('{"b":2,"a":1}', $scopeId);
            $store->tryLock($tx, $call);
            $store->remember($tx, $call, $initial);
        });

        // Case 2: Identical key + canonical JCS payload raises WireReplayRace with asReplay() result.
        $replayed = $this->db->transaction(static function (PostgresConnection $tx) use ($store, $makeCall, $accountId, $scopeId, $initial): WireResult {
            $tx->selectOne("SELECT set_config('app.account_id', ?, true)", [$accountId]);
            $call = $makeCall('{"a":1,"b":2}', $scopeId);
            try {
                $store->remember($tx, $call, $initial);
                self::fail('Expected WireReplayRace on duplicate key + payload.');
            } catch (WireReplayRace $race) {
                return $race->replay;
            }
        });
        self::assertTrue($replayed->replayed);
        self::assertSame(200, $replayed->status);
        self::assertSame(7, $replayed->revision);
        self::assertEquals($payload, $replayed->data);

        // Case 3: Same key with different payload => 409 idempotency_payload_mismatch.
        $this->db->transaction(static function (PostgresConnection $tx) use ($store, $makeCall, $accountId, $scopeId, $initial): void {
            $tx->selectOne("SELECT set_config('app.account_id', ?, true)", [$accountId]);
            $call = $makeCall('{"a":99,"b":2}', $scopeId);
            try {
                $store->remember($tx, $call, $initial);
                self::fail('Expected WireError idempotency_payload_mismatch.');
            } catch (WireError $err) {
                self::assertSame(409, $err->status);
                self::assertSame('idempotency_payload_mismatch', $err->errorCode);
            }
        });

        // Case 4: Same key with different scopeId => 409 idempotency_scope_mismatch.
        $this->db->transaction(static function (PostgresConnection $tx) use ($store, $makeCall, $accountId, $otherScopeId, $initial): void {
            $tx->selectOne("SELECT set_config('app.account_id', ?, true)", [$accountId]);
            $call = $makeCall('{"a":1,"b":2}', $otherScopeId);
            try {
                $store->remember($tx, $call, $initial);
                self::fail('Expected WireError idempotency_scope_mismatch.');
            } catch (WireError $err) {
                self::assertSame(409, $err->status);
                self::assertSame('idempotency_scope_mismatch', $err->errorCode);
            }
        });

        // Case 5: Duplicate JSON key rejected before DB call.
        try {
            $jcs->canonicalize('{"a":1,"a":2}');
            self::fail('Expected DuplicateJsonKeyException.');
        } catch (DuplicateJsonKeyException) {
            self::addToAssertionCount(1);
        }

        // Case 6: purge() removes expired rows and keeps unexpired rows.
        $this->db->transaction(function (PostgresConnection $tx) use ($store, $makeCall, $accountId, $scopeId, $initial): void {
            $tx->selectOne("SELECT set_config('app.account_id', ?, true)", [$accountId]);
            $expiredCall = $makeCall('{"a":1}', $scopeId, 'j06-expired');
            $store->remember($tx, $expiredCall, $initial);
            $tx->update(
                sprintf('UPDATE "%s"."j06_wire_commands" SET expires_at = clock_timestamp() - interval \'5 seconds\' WHERE idempotency_key = ?', $this->schema),
                ['j06-expired'],
            );
            $deleted = $store->purge($tx, 100);
            self::assertSame(1, $deleted);
            $remaining = (int) $tx->selectOne(sprintf('SELECT count(*) AS c FROM "%s"."j06_wire_commands"', $this->schema))->c;
            self::assertSame(1, $remaining);
        });
    }
}
