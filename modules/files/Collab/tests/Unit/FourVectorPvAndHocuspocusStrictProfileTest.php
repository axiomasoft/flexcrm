<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Tests;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Collab\Domain\Revocation\FourVector;
use FlexCrm\Modules\Collab\Infrastructure\Hocuspocus\CollabHubAuthenticator;
use FlexCrm\Modules\DocumentVault\Application\Services\FourVectorPermissionVersionService;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FourVectorPvAndHocuspocusStrictProfileTest extends TestCase
{
    private const string ACCOUNT_ID = '01950000-0000-7000-8000-000000000001';
    private const string COMPANY_ID = '01950000-0000-7000-8000-000000000002';
    private const string USER_ID = '01950000-0000-7000-8000-000000000003';
    private const string ROLE_ID = '01950000-0000-7000-8000-000000000004';
    private const string DRIVE_ID = '01950000-0000-7000-8000-000000000010';
    private const string NODE_ID = '01950000-0000-7000-8000-000000000011';

    public function testFourVectorServiceComputesDetectsDriftAndPublishesWithinSla(): void
    {
        $publishedRedis = [];
        $publishedOutbox = [];
        $wsDisconnects = [];

        $service = new FourVectorPermissionVersionService(
            redisPublisher: static function (string $channel, array $payload) use (&$publishedRedis): void {
                $publishedRedis[] = ['channel' => $channel, 'payload' => $payload];
            },
            outboxPublisher: static function (string $event, array $payload) use (&$publishedOutbox): void {
                $publishedOutbox[] = ['event' => $event, 'payload' => $payload];
            },
            wsDisconnectHandler: static function (string $acc, string $cmp, array $users, array $pv) use (&$wsDisconnects): void {
                $wsDisconnects[] = ['account' => $acc, 'company' => $cmp, 'users' => $users, 'pv' => $pv];
            },
        );

        $ctx = $this->makeContext();
        $v1 = $service->computeVector(revEpoch: 2, roleEpoch: 3, seatPolicyEpoch: 1, aclEpoch: 4, ctx: $ctx);
        $service->assertCurrent($v1, $v1);

        $bumped = $service->bumpAndNotify(
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            coordinate: 'acl_epoch',
            currentVector: $v1,
            revokedUserIds: [self::USER_ID],
            principalUrns: ['urn:flex:project:'.self::DRIVE_ID.':member'],
        );

        self::assertSame(5, $bumped['vector']['acl_epoch']);
        self::assertSame(FourVectorPermissionVersionService::EFFECTIVE_PERMISSIONS_EVENT, $bumped['outbox_event']);
        self::assertSame(FourVectorPermissionVersionService::PRINCIPAL_SYNC_CHANNEL, $bumped['channel']);
        self::assertLessThan(FourVectorPermissionVersionService::WS_DISCONNECT_SLA_MS, $bumped['elapsed_ms']);
        self::assertCount(1, $publishedRedis);
        self::assertCount(1, $publishedOutbox);
        self::assertCount(1, $wsDisconnects);

        $this->expectException(DomainProblem::class);
        $service->assertCurrent($v1, $bumped['vector']);
    }

    public function testAuthenticatorAcceptsValidRoomStrictBrowserAndServerClientIds(): void
    {
        $seq = 0;
        $auth = new CollabHubAuthenticator(
            redisMonotonicSeq: static function () use (&$seq): int {
                return ++$seq;
            },
            currentVectorResolver: static fn (): FourVector => new FourVector(4, 3, 2, 1),
        );

        $browserSession = $auth->onAuthenticate([
            'room_name' => 'collab-room-01950000000070008000',
            'company_id' => self::COMPANY_ID,
            'drive_id' => self::DRIVE_ID,
            'node_id' => self::NODE_ID,
            'strict_profile' => true,
            'client_kind' => 'browser',
            'client_id' => 4_294_967_295, // 2^32 - 1
            'ability' => 'write',
            'legal_hold_active' => false,
            'pv' => ['drive' => 4, 'node' => 3, 'subject' => 2, 'global' => 1],
        ]);

        self::assertTrue($browserSession->strictProfile);
        self::assertFalse($browserSession->readOnly);
        self::assertTrue($browserSession->canCompact);
        self::assertTrue($browserSession->canDeleteVersions);
        self::assertSame(4_294_967_295, $browserSession->clientId);
        $auth->assertMutationAllowed($browserSession, 'append');

        $serverSession = $auth->onAuthenticate([
            'room_name' => 'collab-room-01950000000070008000',
            'company_id' => self::COMPANY_ID,
            'drive_id' => self::DRIVE_ID,
            'node_id' => self::NODE_ID,
            'strict_profile' => true,
            'client_kind' => 'server',
            'ability' => 'write',
            'pv' => ['drive' => 4, 'node' => 3, 'subject' => 2, 'global' => 1],
        ]);

        self::assertGreaterThanOrEqual(1 << 33, $serverSession->clientId);
        self::assertSame((1 << 33) + 1, $serverSession->clientId);
    }

    #[DataProvider('invalidRoomNames')]
    public function testRejectsInvalidOrShortRoomNames(string $roomName): void
    {
        $auth = new CollabHubAuthenticator();

        try {
            $_ = $auth->onAuthenticate([
                'room_name' => $roomName,
                'client_kind' => 'browser',
                'client_id' => 10,
                'pv' => ['drive' => 1, 'node' => 1, 'subject' => 1, 'global' => 1],
            ]);
            self::fail('Expected invalid room name to be rejected.');
        } catch (DomainProblem $problem) {
            self::assertSame('collab.invalid_room_name', $problem->errorCode);
            self::assertSame(403, $problem->httpStatus());
        }
    }

    /** @return array<string, array{0: string}> */
    public static function invalidRoomNames(): array
    {
        return [
            'too short (23 chars)' => [str_repeat('a', 23)],
            'too long (257 chars)' => [str_repeat('a', 257)],
            'contains slash' => ['collab-room/01950000000070008000'],
            'contains space' => ['collab-room 01950000000070008000'],
            'contains dot' => ['collab-room.01950000000070008000'],
        ];
    }

    public function testRejectsOutOfRangeBrowserAndServerClientIds(): void
    {
        $auth = new CollabHubAuthenticator();

        foreach ([-1, 1 << 32, 1 << 33] as $badBrowserId) {
            try {
                $auth->validateBrowserClientId($badBrowserId);
                self::fail('Expected invalid browser clientID to throw.');
            } catch (DomainProblem $problem) {
                self::assertSame('collab.invalid_client_id', $problem->errorCode);
            }
        }

        try {
            $auth->validateServerClientId((1 << 33) - 1);
            self::fail('Expected invalid server clientID to throw.');
        } catch (DomainProblem $problem) {
            self::assertSame('collab.invalid_client_id', $problem->errorCode);
        }
    }

    public function testForcesReadOnlyAndBlocksCompactionUnderLegalHoldOrReadAbility(): void
    {
        $auth = new CollabHubAuthenticator();

        foreach (['read', 'view', 'comment', 'none', ''] as $nonWriteAbility) {
            $readSession = $auth->onAuthenticate([
                'room_name' => 'collab-room-01950000000070008000',
                'company_id' => self::COMPANY_ID,
                'drive_id' => self::DRIVE_ID,
                'node_id' => self::NODE_ID,
                'client_kind' => 'browser',
                'client_id' => 42,
                'ability' => $nonWriteAbility,
                'legal_hold_active' => false,
                'pv' => ['drive' => 1, 'node' => 1, 'subject' => 1, 'global' => 1],
            ]);
            self::assertTrue($readSession->readOnly, "Ability '$nonWriteAbility' must fail closed to readOnly.");
            self::assertFalse($readSession->canCompact);
            self::assertFalse($readSession->canDeleteVersions);

            try {
                $auth->assertMutationAllowed($readSession, 'compact');
                self::fail("Read-only session for ability '$nonWriteAbility' must forbid compaction.");
            } catch (DomainProblem $problem) {
                self::assertSame('collab.read_only_session', $problem->errorCode);
                self::assertSame(403, $problem->httpStatus());
            }
        }

        $holdSession = $auth->onAuthenticate([
            'room_name' => 'collab-room-01950000000070008000',
            'company_id' => self::COMPANY_ID,
            'drive_id' => self::DRIVE_ID,
            'node_id' => self::NODE_ID,
            'client_kind' => 'browser',
            'client_id' => 42,
            'ability' => 'write',
            'legal_hold_active' => true,
            'pv' => ['drive' => 1, 'node' => 1, 'subject' => 1, 'global' => 1],
        ]);
        self::assertTrue($holdSession->readOnly);
        self::assertFalse($holdSession->canCompact);
        self::assertFalse($holdSession->canDeleteVersions);

        try {
            $auth->assertMutationAllowed($holdSession, 'delete_version');
            self::fail('LegalHold must forbid version deletion.');
        } catch (DomainProblem $problem) {
            self::assertSame('collab.blocked_by_legal_hold', $problem->errorCode);
            self::assertSame(423, $problem->httpStatus());
        }
    }

    public function testRejectsStaleFourVectorOnAuthenticate(): void
    {
        $auth = new CollabHubAuthenticator(
            currentVectorResolver: static fn (): FourVector => new FourVector(4, 3, 2, 2),
        );

        try {
            $_ = $auth->onAuthenticate([
                'room_name' => 'collab-room-01950000000070008000',
                'company_id' => self::COMPANY_ID,
                'drive_id' => self::DRIVE_ID,
                'node_id' => self::NODE_ID,
                'client_kind' => 'browser',
                'client_id' => 7,
                'pv' => ['drive' => 4, 'node' => 3, 'subject' => 2, 'global' => 1],
            ]);
            self::fail('Expected stale 4-vector pv to be rejected.');
        } catch (DomainProblem $problem) {
            self::assertSame('collab.stale_permission_version', $problem->errorCode);
            self::assertSame(409, $problem->httpStatus());
        }
    }

    private function makeContext(): OperationContext
    {
        return new OperationContext(
            accountId: UuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: UuidV7::fromString(self::COMPANY_ID),
            companyMode: 'company',
            visibleCompanyIds: [self::COMPANY_ID],
            actorUserId: UuidV7::fromString(self::USER_ID),
            activeRoleId: UuidV7::fromString(self::ROLE_ID),
            orgScopeLtree: '1.2',
            licensedAppSlots: ['plan:base', 'addon:collab'],
            policyEpoch: 3,
            operationId: UuidV7::fromString('01950000-0000-7000-8000-0000000000ff'),
            idempotencyKey: 'at1:approved-1',
            traceparent: '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01',
            deadlineMonotonicNs: (int) hrtime(true) + 5_000_000_000,
            channel: 'wire',
            callerCell: 'crm',
        );
    }
}
