<?php

declare(strict_types=1);

namespace FlexChassis\Outbox\Tests\Unit;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Outbox\Contracts\RemoteCustodyRequest;
use FlexChassis\Outbox\Contracts\RemoteCustodyTransportInterface;
use FlexChassis\Outbox\DirtySet\DirtySetKeySchema;
use FlexChassis\Outbox\DirtySet\PhpRedisDirtySetClient;
use FlexChassis\Outbox\DirtySet\RedisDirtySetCoordinator;
use FlexChassis\Outbox\DirtySet\TenantQuarantinePolicy;
use FlexChassis\Outbox\Intent\CustodyStateMap;
use FlexChassis\Outbox\Intent\IntentState;
use FlexChassis\Outbox\Intent\IntentWorker;
use FlexChassis\Outbox\Intent\RemoteCustodyEffectStore;
use FlexChassis\Outbox\Support\ErrorRedactor;
use FlexChassis\Outbox\Tests\Support\InMemoryDirtySetRedis;
use FlexChassis\Outbox\Tests\Support\OutboxFixture;
use FlexChassis\Wire\Client\WireReceipt;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Jcs\JcsDigest;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOutcome;
use FlexChassis\Wire\WireResult;
use Illuminate\Database\Connection;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

/**
 * Mandatory regression tests for Bug #19 (ErrorRedactor PII scrubbing, EVALSHA recovery,
 * >512 fair cursor anti-starvation) and Bug #1 / #13 (Outbox IntentWorker & RemoteCustodyEffectStore).
 */
final class ErrorRedactorEvalShaAndNoStarvationTest extends TestCase
{
    public function test_error_redactor_scrubs_sql_emails_phones_tokens_and_bounds_to_512_bytes(): void
    {
        $pdoError = new PDOException(
            "SQLSTATE[23505]: Unique violation: contact user@example.com phone +7 (999) 123-45-67 "
            ."auth Bearer secret1234567890abcdef password=topsecret_val "
            ."url https://admin:s3cr3t@db.internal:5432/app?api_key=xyz999 "
            ."hash deadbeefdeadbeefdeadbeefdeadbeef "
            ."(SQL: SELECT * FROM users WHERE email = 'user@example.com' AND token='Bearer secret123456')"
        );
        $pdoError->errorInfo = ['23505', 7, 'duplicate key'];

        $redacted = ErrorRedactor::redact($pdoError);

        $this->assertLessThanOrEqual(ErrorRedactor::MAX_BYTES, strlen($redacted));
        $this->assertStringContainsString('[PDOException sqlstate=23505]', $redacted);
        $this->assertStringNotContainsString('user@example.com', $redacted);
        $this->assertStringNotContainsString('123-45-67', $redacted);
        $this->assertStringNotContainsString('+7 (999)', $redacted);
        $this->assertStringNotContainsString('secret123456', $redacted);
        $this->assertStringNotContainsString('topsecret_val', $redacted);
        $this->assertStringNotContainsString('admin:s3cr3t', $redacted);
        $this->assertStringNotContainsString('xyz999', $redacted);
        $this->assertStringNotContainsString('SELECT * FROM users', $redacted);
        $this->assertStringNotContainsString('deadbeefdeadbeefdeadbeefdeadbeef', $redacted);

        // WireError metadata and strict UTF-8 byte boundary truncation
        $wireError = new WireError('invalid_signature', 401, str_repeat('Ж', 400));
        $wireRedacted = ErrorRedactor::redact($wireError, 128);
        $this->assertLessThanOrEqual(128, strlen($wireRedacted));
        $this->assertTrue(mb_check_encoding($wireRedacted, 'UTF-8') || preg_match('//u', $wireRedacted) === 1);
        $this->assertStringContainsString('[WireError wire=invalid_signature http=401', $wireRedacted);
    }

    public function test_error_redactor_strips_free_form_pii_customer_names_and_json_access_token(): void
    {
        $runtime = new RuntimeException(
            'Sync failed for Customer Ivan Petrov (Alice Smith) payload {"access_token":"ya29.super-secret-oauth-token","refresh_token":"rt_12345","full_name":"Ivan Petrov"}',
            429,
        );
        $redactedRuntime = ErrorRedactor::redact($runtime);

        $this->assertSame('[RuntimeException code=429] category=runtime_error', $redactedRuntime);
        $this->assertStringNotContainsString('Ivan Petrov', $redactedRuntime);
        $this->assertStringNotContainsString('Alice Smith', $redactedRuntime);
        $this->assertStringNotContainsString('access_token', $redactedRuntime);
        $this->assertStringNotContainsString('ya29.super-secret-oauth-token', $redactedRuntime);
        $this->assertStringNotContainsString('refresh_token', $redactedRuntime);

        $pdo = new PDOException('Customer Jane Doe failed with {"access_token":"secret_bearer_xyz"}');
        $pdo->errorInfo = ['23505', 7, 'duplicate key for Jane Doe'];
        $redactedPdo = ErrorRedactor::redact($pdo);

        $this->assertSame('[PDOException sqlstate=23505] category=database_integrity', $redactedPdo);
        $this->assertStringNotContainsString('Jane Doe', $redactedPdo);
        $this->assertStringNotContainsString('access_token', $redactedPdo);
        $this->assertStringNotContainsString('secret_bearer_xyz', $redactedPdo);

        $wire = new WireError('upstream_rejected', 502, 'OAuth failure {"access_token":"jwt.secret.token","customer":"Bob"}');
        $redactedWire = ErrorRedactor::redact($wire);

        $this->assertSame('[WireError wire=upstream_rejected http=502] category=wire_error', $redactedWire);
        $this->assertStringNotContainsString('access_token', $redactedWire);
        $this->assertStringNotContainsString('jwt.secret.token', $redactedWire);
        $this->assertStringNotContainsString('Bob', $redactedWire);
    }

    public function test_php_redis_client_uses_evalsha_and_recovers_from_noscript_after_script_flush(): void
    {
        $script = 'return {KEYS[1], ARGV[1]}';
        $expectedSha = sha1($script);

        $calls = [];
        $scriptLoaded = false;
        $lastError = null;

        if (! class_exists(\Redis::class, false)) {
            eval('class Redis {
                public function isConnected() {}
                public function clearLastError() {}
                public function getLastError() {}
                public function evalSha($sha, $args = [], $numKeys = 0) {}
                public function script($cmd, ...$args) {}
            }');
        }

        $mockRedis = $this->getMockBuilder(\Redis::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['isConnected', 'clearLastError', 'getLastError', 'evalSha', 'script'])
            ->getMock();

        $mockRedis->method('isConnected')->willReturn(true);
        $mockRedis->method('clearLastError')->willReturnCallback(static function () use (&$lastError): bool {
            $lastError = null;

            return true;
        });
        $mockRedis->method('getLastError')->willReturnCallback(static function () use (&$lastError): ?string {
            return $lastError;
        });
        $mockRedis->expects(self::atLeastOnce())->method('evalSha')->willReturnCallback(
            static function (string $sha, array $args = [], int $numKeys = 0) use (&$calls, &$scriptLoaded, &$lastError, $expectedSha): mixed {
                $calls[] = ['op' => 'evalSha', 'sha' => $sha, 'numKeys' => $numKeys];
                if (! $scriptLoaded || $sha !== $expectedSha) {
                    $lastError = 'NOSCRIPT No matching script. Please use EVAL.';

                    return false;
                }

                return [$args[0] ?? null, $args[1] ?? null];
            },
        );
        $mockRedis->method('script')->willReturnCallback(
            static function (string $cmd, mixed ...$args) use (&$calls, &$scriptLoaded, $expectedSha): mixed {
                $calls[] = ['op' => 'script', 'cmd' => $cmd];
                if ($cmd === 'load') {
                    $scriptLoaded = true;

                    return $expectedSha;
                }

                return false;
            },
        );

        $client = new PhpRedisDirtySetClient(connectedRedis: $mockRedis);

        // First call: script not loaded -> NOSCRIPT -> SCRIPT LOAD -> retry EVALSHA
        $res1 = $client->evalLua($script, ['k1'], ['v1']);
        $this->assertSame(['k1', 'v1'], $res1);
        $this->assertCount(3, $calls);
        $this->assertSame('evalSha', $calls[0]['op']);
        $this->assertSame('script', $calls[1]['op']);
        $this->assertSame('load', $calls[1]['cmd']);
        $this->assertSame('evalSha', $calls[2]['op']);

        // Second call: hits cached SHA directly without SCRIPT LOAD
        $res2 = $client->evalLua($script, ['k2'], ['v2']);
        $this->assertSame(['k2', 'v2'], $res2);
        $this->assertCount(4, $calls);

        // Simulate SCRIPT FLUSH -> recovers again automatically via NOSCRIPT -> SCRIPT LOAD
        $scriptLoaded = false;
        $res3 = $client->evalLua($script, ['k3'], ['v3']);
        $this->assertSame(['k3', 'v3'], $res3);
        $this->assertCount(7, $calls);
        $this->assertSame('script', $calls[5]['op']);
    }

    public function test_fair_rotating_cursor_eliminates_starvation_beyond_512_blocked_accounts(): void
    {
        $redis = new InMemoryDirtySetRedis();
        $coordinator = new RedisDirtySetCoordinator($redis, shardCount: 1, keyPrefix: 'fair_test', inflightTtlMs: 60_000);
        $quarantine = new TenantQuarantinePolicy($redis, shardCount: 1, keyPrefix: 'fair_test');

        $keys = new DirtySetKeySchema(1, 'fair_test');
        $nowMs = 1_800_000_000_000;

        // Populate 350 active inflight accounts and 350 quarantined accounts (700 total blocked) in dirty:{0}
        for ($i = 1; $i <= 350; $i++) {
            $acc = sprintf('acc_inflight_%04d', $i);
            $redis->zAdd($keys->dirtyKey(0), 1000 + $i, $acc);
            $redis->zAdd($keys->inflightKey(0), $nowMs + 30_000, $acc);
        }
        for ($i = 351; $i <= 700; $i++) {
            $acc = sprintf('acc_quar_%04d', $i);
            $redis->zAdd($keys->dirtyKey(0), 1000 + $i, $acc);
            $redis->zAdd($keys->quarantineKey(0), $nowMs + 60_000, $acc);
        }

        // Account #701 is ready behind all 700 blocked accounts
        $readyAccount = 'acc_ready_0701';
        $coordinator->signal($readyAccount, 9999);

        // Must be claimed in <= 2 calls to claimNext() (1st scans 512 + prunes quarantined, 2nd resumes from cursor and claims #701)
        $claimed = null;
        $attempts = 0;
        for ($i = 0; $i < 2; $i++) {
            $attempts++;
            $claimed = $coordinator->claimNext(0, $nowMs);
            if ($claimed !== null) {
                break;
            }
        }

        $this->assertNotNull($claimed, 'Ready account #701 behind 700 blocked accounts must NOT starve.');
        $this->assertSame($readyAccount, $claimed->accountId);
        $this->assertLessThanOrEqual(2, $attempts);

        // Quarantined accounts scanned during traversal must have been lazily pruned from dirty:{0}
        $this->assertLessThan(700, $redis->zCard($keys->dirtyKey(0)));
        $this->assertTrue($quarantine->isQuarantined('acc_quar_0400', $nowMs));
    }

    public function test_intent_worker_classifies_signed_not_applied_to_dead_letter_unknown_to_uncertain_and_pg_expired_to_stale(): void
    {
        $canonical = (new JcsCanonicalizer())->canonicalize('{"op":"transfer"}', true);
        $digest = JcsDigest::ofCanonical($canonical)->value;

        $makeRow = static function (string $id, bool $isExpired = false) use ($canonical, $digest): stdClass {
            $row = new stdClass();
            $row->id = $id;
            $row->account_id = OutboxFixture::ACCOUNT_A;
            $row->scope_id = OutboxFixture::COMPANY_A;
            $row->intent_kind = 'custody.transfer';
            $row->idempotency_key = 'idem-'.$id;
            $row->operation_id = UuidV7::generate();
            $row->input_digest = $digest;
            $row->payload_jcs = $canonical;
            $row->state = 'submitting';
            $row->attempts = 1;
            $row->fencing_token = 1;
            $row->lease_token = UuidV7::generate();
            $row->lease_expires_at = '2030-01-01 00:00:00+00';
            $row->expires_at = $isExpired ? '2020-01-01 00:00:00+00' : '2030-01-01 00:00:00+00';
            $row->remote_replayed = null;
            $row->is_expired = $isExpired;

            return $row;
        };

        // Case 1: Signed NotApplied(retryable: false, 422) -> DeadLetter in 1 pass
        $transitions1 = [];
        $db1 = $this->makeIntentStubConnection([$makeRow(UuidV7::generate())], $transitions1);
        $rejectTransport = new class implements RemoteCustodyTransportInterface
        {
            public function dispatch(RemoteCustodyRequest $request): WireReceipt
            {
                return new WireReceipt(
                    operationId: $request->operationId,
                    inputHash: new JcsDigest($request->inputDigest),
                    result: new WireResult(
                        status: 422,
                        outcome: WireOutcome::NotApplied,
                        problem: (object) [
                            'status' => 422,
                            'error_code' => 'duplicate_json_key',
                            'retryable' => false,
                        ],
                    ),
                );
            }
        };
        $res1 = (new IntentWorker($rejectTransport))->processPending($db1, limit: 1);
        $this->assertSame(1, $res1->failedCount);
        $this->assertSame(0, $res1->uncertainCount);
        $this->assertSame('dead_letter', $transitions1[0]['target']);
        $this->assertSame('duplicate_json_key', $transitions1[0]['error_code']);

        // Case 2: WireOutcome::Unknown (502 MITM/proxy) -> Uncertain
        $transitions2 = [];
        $db2 = $this->makeIntentStubConnection([$makeRow(UuidV7::generate())], $transitions2);
        $unknownTransport = new class implements RemoteCustodyTransportInterface
        {
            public function dispatch(RemoteCustodyRequest $request): WireReceipt
            {
                return new WireReceipt(
                    operationId: $request->operationId,
                    inputHash: new JcsDigest($request->inputDigest),
                    result: new WireResult(
                        status: 502,
                        outcome: WireOutcome::Unknown,
                        problem: (object) [
                            'status' => 502,
                            'error_code' => 'response_signature_invalid',
                            'retryable' => true,
                        ],
                    ),
                );
            }
        };
        $res2 = (new IntentWorker($unknownTransport))->processPending($db2, limit: 1);
        $this->assertSame(1, $res2->uncertainCount);
        $this->assertSame(0, $res2->failedCount);
        $this->assertSame('uncertain', $transitions2[0]['target']);

        // Case 3: NotApplied with retryable: true -> Uncertain
        $transitions3 = [];
        $db3 = $this->makeIntentStubConnection([$makeRow(UuidV7::generate())], $transitions3);
        $retryableTransport = new class implements RemoteCustodyTransportInterface
        {
            public function dispatch(RemoteCustodyRequest $request): WireReceipt
            {
                return new WireReceipt(
                    operationId: $request->operationId,
                    inputHash: new JcsDigest($request->inputDigest),
                    result: new WireResult(
                        status: 400,
                        outcome: WireOutcome::NotApplied,
                        problem: (object) [
                            'status' => 400,
                            'error_code' => 'temporary_validation_hold',
                            'retryable' => true,
                        ],
                    ),
                );
            }
        };
        $res3 = (new IntentWorker($retryableTransport))->processPending($db3, limit: 1);
        $this->assertSame(1, $res3->uncertainCount);
        $this->assertSame('uncertain', $transitions3[0]['target']);

        // Case 4: Transport exception is redacted (zero PII/tokens persisted)
        $transitions4 = [];
        $db4 = $this->makeIntentStubConnection([$makeRow(UuidV7::generate())], $transitions4);
        $throwingTransport = new class implements RemoteCustodyTransportInterface
        {
            public function dispatch(RemoteCustodyRequest $request): WireReceipt
            {
                throw new RuntimeException('Call failed for user@example.com Bearer supersecrettoken12345');
            }
        };
        (new IntentWorker($throwingTransport))->processPending($db4, limit: 1);
        $this->assertSame('uncertain', $transitions4[0]['target']);
        $this->assertStringNotContainsString('user@example.com', (string) $transitions4[0]['error_detail']);
        $this->assertStringNotContainsString('supersecrettoken12345', (string) $transitions4[0]['error_detail']);

        // Case 5: PG is_expired = true transitions to ExpiredStale without invoking transport
        $transitions5 = [];
        $db5 = $this->makeIntentStubConnection([$makeRow(UuidV7::generate(), isExpired: true)], $transitions5);
        $dispatched = false;
        $neverCalledTransport = new class($dispatched) implements RemoteCustodyTransportInterface
        {
            public function __construct(private bool &$dispatched) {}

            public function dispatch(RemoteCustodyRequest $request): WireReceipt
            {
                $this->dispatched = true;
                throw new RuntimeException('Must not dispatch expired intent.');
            }
        };
        $res5 = (new IntentWorker($neverCalledTransport))->processPending($db5, limit: 1);
        $this->assertFalse($dispatched);
        $this->assertSame(1, $res5->expiredStaleCount);
        $this->assertSame('expired_stale', $transitions5[0]['target']);

        // Case 6: RemoteCustodyEffectStore uses neutral CustodyStateMap defaults (no product literals)
        $customStates = new CustodyStateMap(
            initialStatus: 'queued',
            inProgressStatus: 'running',
            uncertainStatus: 'ambiguous',
            successStatus: 'settled',
            failureStatus: 'rejected',
            terminalSuccessStatuses: ['settled'],
        );
        $this->assertTrue($customStates->isTerminalSuccess('settled'));
        $this->assertFalse($customStates->isTerminalSuccess('rejected'));
        $store = new RemoteCustodyEffectStore(states: $customStates);
        $this->assertInstanceOf(RemoteCustodyEffectStore::class, $store);
    }

    /**
     * @param  list<stdClass>  $claimedRows
     * @param  list<array<string, mixed>>  $transitions
     */
    private function makeIntentStubConnection(array $claimedRows, array &$transitions): Connection
    {
        $pdo = new PDO('sqlite::memory:');

        return new class($pdo, $claimedRows, $transitions) extends Connection
        {
            /**
             * @param  list<stdClass>  $claimedRows
             * @param  list<array<string, mixed>>  $transitions
             */
            public function __construct(
                PDO $pdo,
                private readonly array $claimedRows,
                private array &$transitions,
            ) {
                parent::__construct($pdo, '', '', ['name' => 'intent-unit']);
            }

            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
            {
                if (str_contains($query, 'claim_intents_v1')) {
                    return $this->claimedRows;
                }

                return [];
            }

            public function selectOne($query, $bindings = [], $useReadPdo = true): mixed
            {
                if (str_contains($query, 'expire_submitting_intents_v1')) {
                    $row = new stdClass();
                    $row->moved = 0;

                    return $row;
                }

                if (str_contains($query, 'transition_intent_v1')) {
                    $this->transitions[] = [
                        'id' => $bindings[0] ?? null,
                        'expected' => $bindings[1] ?? null,
                        'target' => $bindings[4] ?? null,
                        'error_code' => $bindings[7] ?? null,
                        'error_detail' => $bindings[8] ?? null,
                    ];
                    $row = new stdClass();
                    $row->ok = true;

                    return $row;
                }

                return null;
            }
        };
    }
}
