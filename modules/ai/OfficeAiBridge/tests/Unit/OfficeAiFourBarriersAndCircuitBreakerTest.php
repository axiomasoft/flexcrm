<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeAiBridge\Tests\Unit;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\AgentRuntime\Application\Services\ConfirmationGate;
use FlexCrm\Modules\AgentRuntime\Infrastructure\Security\UntrustedContentSanitizer;
use FlexCrm\Modules\OfficeAiBridge\Application\Queries\ExecuteOfficeProtocolInput;
use FlexCrm\Modules\OfficeAiBridge\Application\Queries\ExecuteOfficeProtocolQuery;
use FlexCrm\Modules\OfficeAiBridge\Application\Services\ProjectOfficeStream;
use FlexCrm\Modules\OfficeAiBridge\Domain\Contracts\RealtimeBroker;
use FlexCrm\Modules\OfficeAiBridge\Infrastructure\RedisLuaThreePhaseCircuitBreaker;
use FlexCrm\Modules\OfficeAiBridge\Infrastructure\VaulterAiWireClient;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class OfficeAiFourBarriersAndCircuitBreakerTest extends TestCase
{
    private const string ACCOUNT_ID = '01950000-0000-7000-8000-000000000001';
    private const string COMPANY_ID = '01950000-0000-7000-8000-000000000002';
    private const string ACTOR_ID = '01950000-0000-7000-8000-000000000003';
    private const string ROLE_ID = '01950000-0000-7000-8000-000000000004';
    private const string OP_ID = '01950000-0000-7000-8000-000000000005';
    private const string RUN_ID = '01950000-0000-7000-8000-000000000301';
    private const string SESSION_ID = '01950000-0000-7000-8000-000000000401';
    private const string DOC_ID = '01950000-0000-7000-8000-000000000501';

    #[Test]
    public function rejectsExpiredOrExcessiveTtlAndStalePolicyEpochInBarrier3BeforeCallingVaulterAi(): void
    {
        $nowSec = 1_700_000_000;
        $nowNs = 1_000_000_000_000;
        $vaulterCalled = 0;
        $meteringCalled = 0;

        $hostHash = str_repeat('a', 64);

        $delegation = [
            'run_id' => self::RUN_ID,
            'host_scope_hash' => $hostHash,
            'policy_epoch_at_issue' => 5,
            'created_at_unix' => $nowSec,
            'expires_at_unix' => $nowSec + 901, // > 900s!
            'revoked_at_unix' => null,
            'uses_count' => 0,
            'max_uses' => 4,
        ];

        $query = $this->buildQuery(
            delegationRef: $delegation,
            nowSec: $nowSec,
            nowNs: $nowNs,
            seatGranted: true,
            killSwitchActive: false,
            vaulterCalls: $vaulterCalled,
            meteringCalls: $meteringCalled,
        );

        $ctx = $this->makeContext(policyEpoch: 5, deadlineNs: $nowNs + 2_000_000_000);

        // 1. TTL > 900s -> Barrier 3 rejects before vaulter-ai & metering
        try {
            $_ = $query->execute(new ExecuteOfficeProtocolInput('office.search', self::RUN_ID, self::SESSION_ID, self::DOC_ID, $hostHash), $ctx);
            self::fail('Expected 403 office_ai.delegation_ttl_invalid_or_expired for TTL > 900s.');
        } catch (DomainProblem $e) {
            self::assertSame('office_ai.delegation_ttl_invalid_or_expired', $e->errorCode);
            self::assertSame(0, $vaulterCalled);
            self::assertSame(0, $meteringCalled);
        }

        // 2. Valid TTL (900s) but stale policy_epoch_at_issue (5 != 6) -> Barrier 3 rejects before vaulter-ai
        $delegation['expires_at_unix'] = $nowSec + 900;
        $ctxDrifted = $this->makeContext(policyEpoch: 6, deadlineNs: $nowNs + 2_000_000_000);

        try {
            $_ = $query->execute(new ExecuteOfficeProtocolInput('office.search', self::RUN_ID, self::SESSION_ID, self::DOC_ID, $hostHash), $ctxDrifted);
            self::fail('Expected 403 office_ai.policy_epoch_drifted when policy_epoch_at_issue is stale.');
        } catch (DomainProblem $e) {
            self::assertSame('office_ai.policy_epoch_drifted', $e->errorCode);
            self::assertSame(0, $vaulterCalled);
            self::assertSame(0, $meteringCalled);
        }

        // 3. Valid delegation + matching epoch -> Barrier 3 runs ControLLM CAS and calls vaulter-ai
        $out = $query->execute(new ExecuteOfficeProtocolInput('office.search', self::RUN_ID, self::SESSION_ID, self::DOC_ID, $hostHash), $ctx);
        self::assertSame('ok', $out->status);
        self::assertSame(1, $meteringCalled);
        self::assertSame(1, $vaulterCalled);
    }

    #[Test]
    public function rejectsKillSwitchMissingAppSeatAndInvalidConfirmationTicketInCommit(): void
    {
        $nowSec = 1_700_000_000;
        $nowNs = 1_000_000_000_000;
        $vaulterCalled = 0;
        $meteringCalled = 0;
        $hostHash = str_repeat('b', 64);

        $delegation = [
            'run_id' => self::RUN_ID,
            'host_scope_hash' => $hostHash,
            'policy_epoch_at_issue' => 1,
            'created_at_unix' => $nowSec,
            'expires_at_unix' => $nowSec + 600,
            'revoked_at_unix' => null,
            'uses_count' => 0,
            'max_uses' => 4,
        ];

        // Barrier 1: kill-switch active
        $killedQuery = $this->buildQuery($delegation, $nowSec, $nowNs, true, true, $vaulterCalled, $meteringCalled);
        $ctx = $this->makeContext(1, $nowNs + 2_000_000_000, 'at1:'.str_repeat('f', 64));

        try {
            $_ = $killedQuery->execute(new ExecuteOfficeProtocolInput('office.read', self::RUN_ID, self::SESSION_ID, self::DOC_ID, $hostHash), $ctx);
            self::fail('Expected 403 office_ai.kill_switch_active.');
        } catch (DomainProblem $e) {
            self::assertSame('office_ai.kill_switch_active', $e->errorCode);
        }

        // Barrier 1: missing AppSeat
        $noSeatQuery = $this->buildQuery($delegation, $nowSec, $nowNs, false, false, $vaulterCalled, $meteringCalled);
        try {
            $_ = $noSeatQuery->execute(new ExecuteOfficeProtocolInput('office.read', self::RUN_ID, self::SESSION_ID, self::DOC_ID, $hostHash), $ctx);
            self::fail('Expected 403 access.app_seat_required.');
        } catch (DomainProblem $e) {
            self::assertSame('access.app_seat_required', $e->errorCode);
        }

        // Barrier 4: office.commit MUST NOT accept $ctx->idempotencyKey in place of ConfirmationGate approvalTicket
        $validQuery = $this->buildQuery($delegation, $nowSec, $nowNs, true, false, $vaulterCalled, $meteringCalled);
        try {
            $_ = $validQuery->execute(
                new ExecuteOfficeProtocolInput(
                    action: 'office.commit',
                    runId: self::RUN_ID,
                    sessionId: self::SESSION_ID,
                    documentId: self::DOC_ID,
                    hostScopeHash: $hostHash,
                    arguments: [
                        'proposal_id' => '01950000-0000-7000-8000-000000000901',
                        'digest' => str_repeat('c', 64),
                        'expected_base_revision' => 3,
                        'read_token' => 'aead_tok_1',
                    ],
                    approvalTicket: $ctx->idempotencyKey,
                    gateId: 'gate_1',
                ),
                $ctx,
            );
            self::fail('Expected 403 office_ai.confirmation_ticket_invalid when ticket != JCS hash.');
        } catch (DomainProblem $e) {
            self::assertSame('office_ai.confirmation_ticket_invalid', $e->errorCode);
        }

        // Duplicate JSON keys rejected (S02)
        try {
            $_ = $validQuery->execute(
                new ExecuteOfficeProtocolInput(
                    action: 'office.prepare',
                    runId: self::RUN_ID,
                    sessionId: self::SESSION_ID,
                    documentId: self::DOC_ID,
                    hostScopeHash: $hostHash,
                    rawArgumentsJson: '{"proposal_id":"1","proposal_id":"2"}',
                ),
                $ctx,
            );
            self::fail('Expected 400 on duplicate JSON key.');
        } catch (DomainProblem $e) {
            self::assertSame('office_ai.invalid_json_arguments', $e->errorCode);
            self::assertSame(400, $e->httpStatus());
        }
    }

    #[Test]
    public function redisLuaThreePhaseCircuitBreakerTransitionsClosedOpenHalfOpenClosed(): void
    {
        $now = 1_700_000_000;
        $redisHashes = [];

        $luaEvaluator = static function (string $script, array $keys, array $args) use (&$redisHashes): string {
            $key = $keys[0];
            $redisHashes[$key] ??= ['state' => 'closed', 'failures' => 0, 'probes' => 0, 'opened_at' => 0];

            if ($script === RedisLuaThreePhaseCircuitBreaker::LUA_ALLOW_SCRIPT) {
                $tNow = (int) $args[0];
                $cooldown = (int) $args[1];
                $maxProbes = (int) $args[2];
                $state = $redisHashes[$key]['state'];
                if ($state === 'open') {
                    if (($tNow - $redisHashes[$key]['opened_at']) >= $cooldown) {
                        $redisHashes[$key]['state'] = 'half_open';
                        $redisHashes[$key]['probes'] = 1;

                        return 'half_open';
                    }

                    return 'open';
                }
                if ($state === 'half_open') {
                    if ($redisHashes[$key]['probes'] >= $maxProbes) {
                        return 'open';
                    }
                    ++$redisHashes[$key]['probes'];

                    return 'half_open';
                }

                return 'closed';
            }

            if ($script === RedisLuaThreePhaseCircuitBreaker::LUA_FAILURE_SCRIPT) {
                $tNow = (int) $args[0];
                $threshold = (int) $args[1];
                if ($redisHashes[$key]['state'] === 'half_open') {
                    $redisHashes[$key]['state'] = 'open';
                    $redisHashes[$key]['opened_at'] = $tNow;
                    $redisHashes[$key]['probes'] = 0;

                    return 'open';
                }
                ++$redisHashes[$key]['failures'];
                if ($redisHashes[$key]['failures'] >= $threshold) {
                    $redisHashes[$key]['state'] = 'open';
                    $redisHashes[$key]['opened_at'] = $tNow;
                    $redisHashes[$key]['probes'] = 0;

                    return 'open';
                }

                return 'closed';
            }

            if ($script === RedisLuaThreePhaseCircuitBreaker::LUA_SUCCESS_SCRIPT) {
                $redisHashes[$key] = ['state' => 'closed', 'failures' => 0, 'probes' => 0, 'opened_at' => 0];

                return 'closed';
            }

            return $redisHashes[$key]['state'];
        };

        $cb = new RedisLuaThreePhaseCircuitBreaker(
            luaEvaluator: $luaEvaluator,
            clockSeconds: static function () use (&$now): int {
                return $now;
            },
            failureThreshold: 2,
            cooldownSeconds: 30,
            halfOpenMaxProbes: 1,
        );

        $key = 'reverb:'.self::ACCOUNT_ID;
        self::assertSame('closed', $cb->allowRequest($key));
        self::assertSame('closed', $cb->recordFailure($key));
        self::assertSame('open', $cb->recordFailure($key));

        // Open rejects immediately
        try {
            $_ = $cb->allowRequest($key);
            self::fail('Expected 503 office_ai.reverb_circuit_open when circuit is OPEN.');
        } catch (DomainProblem $e) {
            self::assertSame('office_ai.reverb_circuit_open', $e->errorCode);
            self::assertSame(503, $e->httpStatus());
        }

        // Advance past cooldown -> half_open admits 1 probe
        $now += 31;
        self::assertSame('half_open', $cb->allowRequest($key));

        // Probe failure immediately re-opens
        self::assertSame('open', $cb->recordFailure($key));

        // Advance past cooldown -> half_open -> probe success closes circuit
        $now += 31;
        self::assertSame('half_open', $cb->allowRequest($key));
        self::assertSame('closed', $cb->recordSuccess($key));
        self::assertSame('closed', $cb->state($key));
    }

    /**
     * @param array<string, mixed> $delegationRef
     */
    private function buildQuery(
        array &$delegationRef,
        int &$nowSec,
        int &$nowNs,
        bool $seatGranted,
        bool $killSwitchActive,
        int &$vaulterCalls,
        int &$meteringCalls,
    ): ExecuteOfficeProtocolQuery {
        $wireClient = new VaulterAiWireClient(
            wireRpcTransport: static fn (): array => [
                'excerpt' => 'doc text',
                'read_token' => 'tok',
                'expires_at' => '2026-12-04T12:30:00Z',
                'ttl_seconds' => 900,
                'pv' => ['read' => true, 'comment' => true, 'suggest' => true, 'edit' => false],
                'knk_document_id' => null,
            ],
            transactionLevelProbe: static fn (): int => 0,
            monotonicClockNs: static function () use (&$nowNs): int {
                return $nowNs;
            },
        );

        $broker = new class implements RealtimeBroker {
            public function publish(string $accountId, string $sessionId, string $eventType, array $payload, ?string $cursorId = null): array
            {
                return ['stream_id' => '1-0', 'channel' => 'private-acc', 'published' => true];
            }

            public function readSinceCursor(string $accountId, string $sessionId, string $afterCursor = '0-0', int $limit = 100): array
            {
                return [];
            }

            public function authorizeChannel(string $accountId, string $sessionId, string $socketId): array
            {
                return ['channel' => 'private-acc', 'auth' => 'a', 'user_data' => '{}', 'user_auth' => 'b'];
            }
        };

        $stream = new ProjectOfficeStream(
            broker: $broker,
            outboxIntentLoader: static fn (): array => [],
            outboxCursorCommitter: static function (): void {},
            piiTokenResolver: static fn (): ?string => null,
            transactionLevelProbe: static fn (): int => 0,
            monotonicClockNs: static function () use (&$nowNs): int {
                return $nowNs;
            },
        );

        return new ExecuteOfficeProtocolQuery(
            wireClient: $wireClient,
            streamProjector: $stream,
            sanitizer: new UntrustedContentSanitizer(),
            entitlementAndSeatChecker: static fn (): bool => $seatGranted,
            redisKillSwitchProbe: static fn (): bool => $killSwitchActive,
            delegationLoader: static function () use (&$delegationRef): array {
                return $delegationRef;
            },
            controLlmCasGuard: static function () use (&$meteringCalls): void {
                ++$meteringCalls;
            },
            taintLatch: static function (): void {},
            confirmationGateCreator: static fn (string $a, string $c, string $act, string $t, array $args, string $hash): array => [
                'gate_id' => 'gate_1',
                'payload_jcs_hash' => $hash,
            ],
            confirmationGateVerifier: static fn (): bool => true,
            vaulterProtocolExecutor: static function () use (&$vaulterCalls): array {
                ++$vaulterCalls;

                return ['hits' => []];
            },
            clockSeconds: static function () use (&$nowSec): int {
                return $nowSec;
            },
        );
    }

    private function makeContext(int $policyEpoch, int $deadlineNs, ?string $idempotencyKey = null): OperationContext
    {
        return new OperationContext(
            accountId: UuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: UuidV7::fromString(self::COMPANY_ID),
            companyMode: 'scoped',
            visibleCompanyIds: [self::COMPANY_ID],
            actorUserId: UuidV7::fromString(self::ACTOR_ID),
            activeRoleId: UuidV7::fromString(self::ROLE_ID),
            orgScopeLtree: 'root.office',
            licensedAppSlots: ['plan:base'],
            policyEpoch: $policyEpoch,
            operationId: UuidV7::fromString(self::OP_ID),
            idempotencyKey: $idempotencyKey,
            traceparent: '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            deadlineMonotonicNs: $deadlineNs,
            channel: 'mcp',
        );
    }
}
