<?php

declare(strict_types=1);

namespace FlexChassis\Outbox\Tests\Unit;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Tests\Support\FakePgConnection;
use FlexChassis\Outbox\Contracts\RemoteCustodyRequest;
use FlexChassis\Outbox\Intent\CustodyStateMap;
use FlexChassis\Outbox\Intent\IntentState;
use FlexChassis\Outbox\Intent\InvalidIntentTransitionException;
use FlexChassis\Outbox\Intent\RemoteCustodyEffectStore;
use FlexChassis\Outbox\Intent\WireRemoteCustodyTransport;
use FlexChassis\Outbox\Contracts\RemoteCustodyTransportInterface;
use FlexChassis\Outbox\Tests\Support\OutboxFixture;
use FlexChassis\Outbox\Writer\OutboxIoInTransactionException;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Jcs\JcsDigest;
use FlexChassis\Wire\Signing\KeyRingInterface;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\Signing\WireKey;
use FlexChassis\Wire\Signing\WireSigner;
use FlexChassis\Wire\Testing\ContractDouble;
use FlexChassis\Wire\Testing\DoubleServer;
use FlexChassis\Wire\Testing\FaultMode;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use PHPUnit\Framework\TestCase;

final class IntentStateAndCustodyUnitTest extends TestCase
{
    public function test_intent_state_machine_forbids_submitting_or_uncertain_back_to_pending(): void
    {
        $this->assertTrue(IntentState::Pending->canTransitionTo(IntentState::Submitting));
        $this->assertTrue(IntentState::Submitting->canTransitionTo(IntentState::Uncertain));
        $this->assertTrue(IntentState::Uncertain->canTransitionTo(IntentState::Completed));
        $this->assertTrue(IntentState::Uncertain->canTransitionTo(IntentState::Published));

        $this->assertFalse(IntentState::Submitting->canTransitionTo(IntentState::Pending));
        $this->assertFalse(IntentState::Uncertain->canTransitionTo(IntentState::Pending));

        try {
            IntentState::Submitting->assertTransitionAllowed(IntentState::Pending);
            $this->fail('Expected submitting -> pending to throw.');
        } catch (InvalidIntentTransitionException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(InvalidIntentTransitionException::class);
        IntentState::Uncertain->assertTransitionAllowed(IntentState::Pending);
    }

    public function test_remote_custody_refuses_dispatch_inside_transaction_and_handles_wire_replay(): void
    {
        $keys = new class implements KeyRingInterface
        {
            public function signingKey(string $issuerCell): WireKey
            {
                return new WireKey('k1', hash('sha256', $issuerCell, true));
            }

            public function verificationKey(string $issuerCell, string $kid): ?WireKey
            {
                return $kid === 'k1' ? $this->signingKey($issuerCell) : null;
            }
        };

        $nowMs = 1_795_975_200_000;
        $cells = ['central', 'crm'];
        $callerProto = new WireProtocol(new WireHeaderConfig('FlexTest', 'crm', $cells, 'central'), $keys, static fn (): int => $nowMs, static fn (): int => 0);
        $serverProto = new WireProtocol(new WireHeaderConfig('FlexTest', 'central', $cells, 'central'), $keys, static fn (): int => $nowMs, static fn (): int => 0);
        $op = new WireOperation('cp.quotas.acquire_seat', 'POST', '/internal/v1/entitlements/acquire-seat', true, true);
        $double = new ContractDouble(new DoubleServer($serverProto, $op), FaultMode::Replay);

        $db = new FakePgConnection();
        $client = new WireClient($callerProto, $double, static fn (): array => [$db]);
        $transport = new WireRemoteCustodyTransport(
            client: $client,
            resolveOperation: static fn (): WireOperation => $op,
            resolveContext: static fn (RemoteCustodyRequest $req): WireContext => WireContext::fromClaims([
                'account_id' => $req->accountId,
                'incarnation' => '0194f3a0-0003-7000-8000-000000000004',
                'scope_id' => null,
                'scope_mode' => 'system',
                'actor_id' => OutboxFixture::ACTOR_A,
                'active_role_id' => null,
                'active_role_slug' => null,
                'role_revision' => 1,
                'policy_epoch' => 1,
                'access_epoch' => 1,
                'org_epoch' => 1,
                'issuer_cell' => 'crm',
                'audience_cell' => 'central',
                'issued_at_unix_ms' => $nowMs,
                'nonce' => '0011223344556677',
                'hop_count' => 0,
            ], $callerProto->headers, true),
        );

        $canonical = (new JcsCanonicalizer())->canonicalize('{"seat":"owner"}', true);
        $req = new RemoteCustodyRequest(
            accountId: OutboxFixture::ACCOUNT_A,
            scopeId: null,
            intentKind: 'seat_acquire',
            idempotencyKey: 'seat:1',
            operationId: UuidV7::generate(),
            inputDigest: JcsDigest::ofCanonical($canonical)->value,
            canonicalPayloadJson: $canonical,
            traceparent: OutboxFixture::TRACEPARENT,
        );

        $store = new RemoteCustodyEffectStore();
        $receipt = $store->dispatchRemote($db, $transport, $req);
        $this->assertTrue($receipt->replayed);

        $db->beginTransaction();
        try {
            $this->expectException(OutboxIoInTransactionException::class);
            $store->dispatchRemote($db, $transport, $req);
        } finally {
            $db->rollBack();
        }
    }

    public function test_execute_three_phase_skips_dispatch_when_status_is_terminal_success_in_state_map(): void
    {
        $states = new CustodyStateMap(
            initialStatus: 'queued',
            inProgressStatus: 'dispatching',
            uncertainStatus: 'ambiguous',
            successStatus: 'settled',
            failureStatus: 'rejected',
            extraAllowedStatuses: ['archived_ok'],
            terminalSuccessStatuses: ['settled', 'archived_ok'],
        );

        $canonical = (new JcsCanonicalizer())->canonicalize('{"op":"seat"}', true);
        $digest = JcsDigest::ofCanonical($canonical)->value;
        $effectId = UuidV7::generate();
        $opId = UuidV7::generate();

        $row = (object) [
            'id' => $effectId,
            'account_id' => OutboxFixture::ACCOUNT_A,
            'scope_id' => OutboxFixture::COMPANY_A,
            'effect_kind' => 'seat_acquire',
            'idempotency_key' => 'seat:terminal-success',
            'operation_id' => $opId,
            'input_digest' => $digest,
            'status' => 'archived_ok',
            'remote_replayed' => true,
            'remote_status' => 200,
        ];

        $db = new class(new \PDO('sqlite::memory:'), $row) extends \Illuminate\Database\Connection
        {
            public function __construct(\PDO $pdo, private object $row)
            {
                parent::__construct($pdo);
            }

            public function selectOne($query, $bindings = [], $useReadPdo = true): mixed
            {
                return $this->row;
            }
        };

        $transport = new class implements RemoteCustodyTransportInterface
        {
            public int $calls = 0;

            public function dispatch(RemoteCustodyRequest $request): \FlexChassis\Wire\Client\WireReceipt
            {
                $this->calls++;
                throw new \RuntimeException('Transport dispatch must NOT be called for terminalSuccessStatuses.');
            }
        };

        $store = new RemoteCustodyEffectStore(states: $states);
        $result = $store->executeThreePhase(
            db: $db,
            transport: $transport,
            accountId: OutboxFixture::ACCOUNT_A,
            scopeId: OutboxFixture::COMPANY_A,
            effectKind: 'seat_acquire',
            idempotencyKey: 'seat:terminal-success',
            payload: ['op' => 'seat'],
        );

        $this->assertSame(0, $transport->calls);
        $this->assertNull($result['receipt']);
        $this->assertTrue($result['finalize']->alreadyFinalized);
        $this->assertSame('archived_ok', $result['finalize']->currentStatus);
    }
}
