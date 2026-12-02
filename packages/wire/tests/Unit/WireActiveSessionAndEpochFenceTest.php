<?php

declare(strict_types=1);

namespace FlexChassis\Wire\Tests\Unit;

use FlexChassis\Wire\Server\AuthzSnapshot;
use FlexChassis\Wire\Server\PgAccessEpochFence;
use FlexChassis\Wire\Server\PolicyEpochDriftException;
use FlexChassis\Wire\Server\WireActiveSession;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Tests\Support\WireFixture as F;
use FlexChassis\Wire\WireError;
use Illuminate\Database\ConnectionInterface;
use PDOException;
use PHPUnit\Framework\TestCase;

final class WireActiveSessionAndEpochFenceTest extends TestCase
{
    public function testExtractsValidActiveSessionAndVerifiesEpochFence(): void
    {
        $session = WireActiveSession::from('sess_abc-123:45', 'web_session');
        self::assertSame('sess_abc-123:45', $session->key);
        self::assertSame('web_session', $session->channel);

        $f = new F();
        $identity = WireContext::fromClaims(F::claims(), $f->headerConfig());
        $snapshot = new AuthzSnapshot(
            policyEpoch: $identity->policyEpoch,
            activeRoleVersion: $identity->roleRevision,
            accessEpoch: $identity->accessEpoch,
            orgEpoch: $identity->orgEpoch,
        );

        $db = $this->createMock(ConnectionInterface::class);
        $db->expects(self::once())->method('transactionLevel')->willReturn(1);
        $db->expects(self::once())->method('statement')->with("SET LOCAL lock_timeout = '1ms'")->willReturn(true);
        $db->expects(self::once())->method('selectOne')->willReturn((object) ['is_current' => true]);

        $fence = new PgAccessEpochFence();
        $fence->assertCurrent($db, $identity, $session, $snapshot);
    }

    public function testRejectsInvalidSessionChannel(): void
    {
        $this->expectException(WireError::class);
        $this->expectExceptionMessage('A current active role session is required.');

        WireActiveSession::from('sess_1', 'unknown_channel');
    }

    public function testRejectsNonActiveTransactionOrRoleRevisionDrift(): void
    {
        $session = WireActiveSession::from('sess_1', 'queue_job');
        $f = new F();
        $identity = WireContext::fromClaims(F::claims(), $f->headerConfig());
        $snapshot = new AuthzSnapshot(
            policyEpoch: $identity->policyEpoch,
            activeRoleVersion: $identity->roleRevision + 1,
            accessEpoch: $identity->accessEpoch,
            orgEpoch: $identity->orgEpoch,
        );

        $db = $this->createStub(ConnectionInterface::class);
        $db->method('transactionLevel')->willReturn(1);

        $this->expectException(PolicyEpochDriftException::class);
        (new PgAccessEpochFence())->assertCurrent($db, $identity, $session, $snapshot);
    }

    public function testTranslatesStaleAuthzFencePdoExceptionToPolicyEpochDriftException(): void
    {
        $session = WireActiveSession::from('sess_1', 'mcp_session');
        $f = new F();
        $identity = WireContext::fromClaims(F::claims(), $f->headerConfig());
        $snapshot = new AuthzSnapshot(
            policyEpoch: $identity->policyEpoch,
            activeRoleVersion: $identity->roleRevision,
            accessEpoch: $identity->accessEpoch,
            orgEpoch: $identity->orgEpoch,
        );

        $error = new PDOException('Stale authz fence');
        $error->errorInfo = ['P0001', 7, "ERROR:  stale_authz_fence\nCONTEXT:  verify_epoch_fence_v1"];

        $db = $this->createStub(ConnectionInterface::class);
        $db->method('transactionLevel')->willReturn(1);
        $db->method('statement')->willReturn(true);
        $db->method('selectOne')->willThrowException($error);

        $this->expectException(PolicyEpochDriftException::class);
        (new PgAccessEpochFence())->assertCurrent($db, $identity, $session, $snapshot);
    }
}
