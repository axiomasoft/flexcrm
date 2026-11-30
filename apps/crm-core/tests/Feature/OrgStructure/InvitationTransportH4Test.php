<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\OrgStructure;

use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireTransportInterface;
use FlexChassis\Wire\Tests\Support\WireFixture;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\OrgStructure\Application\InvitationService;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgOutboxPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Infrastructure\UuidV7Generator;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgConnectionResolver;
use FlexCrm\Modules\OrgStructure\Infrastructure\Wire\ControlPlaneIdentityWireClient;
use Illuminate\Database\Connection;
use Illuminate\Database\SQLiteConnection;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 5).'/packages/wire/tests/Support/WireFixture.php';

#[Group('unit')]
final class InvitationTransportH4Test extends TestCase
{
    public function test_signed_invitation_request_treats_email_as_transport_and_stores_only_token_hash(): void
    {
        $fixture = new WireFixture();
        $protocol = $fixture->protocol();
        $authority = $fixture->protocol('control-plane');
        $token = 'test-signed-invitation';
        $expires = '2035-01-01T00:00:00Z';
        $transport = $this->createMock(WireTransportInterface::class);
        $transport->expects(self::once())->method('send')->willReturnCallback(
            static function (WireRequest $request, string $audience, int $timeout) use ($authority, $token, $expires) {
                self::assertSame('control-plane', $audience);
                self::assertGreaterThan(0, $timeout);
                $call = $authority->verifyRequest($request, new WireOperation('cp.identity.issue_invitation', 'POST',
                    '/internal/v1/identity/issue-invitation', accountLevel: true));
                self::assertSame(WireFixture::OPERATION_ID, $call->idempotencyKey);
                self::assertSame('alice.work@example.test', $call->payload()->delivery_email);
                self::assertObjectNotHasProperty('identity_id', $call->payload());
                self::assertSame(WireFixture::ACTOR, $call->payload()->invited_by_identity_id);

                return $authority->response($call, WireResult::applied((object) [
                    'invitation_id' => WireFixture::OPERATION_ID, 'expires_at' => $expires, 'invitation_token' => $token,
                ]));
            },
        );
        $client = new ControlPlaneIdentityWireClient(new WireClient($protocol, $transport, static fn (): array => []), $protocol->headers);
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('insert')->willReturnCallback(
            static function (string $sql, array $bindings) use ($token): bool {
                self::assertStringContainsString('token_hash', $sql);
                self::assertSame(hash('sha256', $token), $bindings[3]);
                self::assertNotContains($token, $bindings);

                return true;
            },
        );
        $service = new InvitationService($this->createStub(OrgTransactionPort::class), new PgConnectionResolver($connection), $client, $this->createStub(OrgOutboxPort::class), new UuidV7Generator());
        $claims = array_replace(WireFixture::claims(), ['issuer_cell' => 'crm-core', 'audience_cell' => 'control-plane']);
        $input = ['delivery_email' => 'alice.work@example.test', 'target_role_id' => WireFixture::ROLE, 'expires_in_seconds' => 60];
        $result = $service->store($claims, $input, $service->issue($claims, WireFixture::OPERATION_ID, $input));
        self::assertSame(['id' => WireFixture::OPERATION_ID, 'company_id' => WireFixture::COMPANY,
            'status' => 'pending', 'expires_at' => $expires], $result);
    }

    #[DataProvider('blockedInvitations')]
    public function test_expired_and_other_identity_replays_stop_before_remote_seat_allocation(string $status, ?string $identity, int $http): void
    {
        $database = new SQLiteConnection(new PDO('sqlite::memory:'));
        $database->statement("ATTACH DATABASE ':memory:' AS org");
        $database->statement('CREATE TABLE org.org_invitations (id TEXT, company_id TEXT, intended_role_id TEXT,
            delivery_email TEXT, status TEXT, accepted_by_identity_id TEXT, expires_at TEXT)');
        $database->table('org.org_invitations')->insert([
            'id' => WireFixture::OPERATION_ID, 'company_id' => WireFixture::COMPANY, 'intended_role_id' => WireFixture::ROLE,
            'delivery_email' => 'alice.work@example.test', 'status' => $status, 'accepted_by_identity_id' => $identity,
            'expires_at' => '2000-01-01T00:00:00Z',
        ]);
        $scope = new ScopeContext('flexcrm', WireFixture::ACCOUNT, WireFixture::INCARNATION, WireFixture::COMPANY,
            ScopeMode::Scoped, [WireFixture::COMPANY], WireFixture::ACTOR, WireFixture::ROLE, SchemaSearchPath::from(['org']));
        $transactions = $this->createStub(OrgTransactionPort::class);
        $transactions->method('scope')->willReturn($scope);
        $transactions->method('acquireAdvisoryXactLock')->willReturn(true);
        $transactions->method('run')->willReturnCallback(static fn (callable $fn) => $database->transaction($fn));
        $protocol = (new WireFixture())->protocol();
        $transport = $this->createMock(WireTransportInterface::class);
        $transport->expects(self::never())->method('send');
        $wire = new ControlPlaneIdentityWireClient(new WireClient($protocol, $transport, static fn (): array => [$database]), $protocol->headers);
        $service = new InvitationService($transactions, new PgConnectionResolver($database), $wire, $this->createStub(OrgOutboxPort::class), new UuidV7Generator());
        $input = [
            'invitation_id' => WireFixture::OPERATION_ID, 'identity_id' => WireFixture::ACTOR, 'target_role_id' => WireFixture::ROLE,
            'profile' => ['email' => 'alice.personal@example.test'],
        ];
        if ($http === 200) {
            self::assertSame(WireFixture::ACTOR, $service->accept(WireFixture::claims(), $input)['org_user_id']);
            return;
        }
        try {
            $service->accept(WireFixture::claims(), $input);
            self::fail('Invalid invitation was accepted.');
        } catch (WireError $problem) {
            self::assertSame($http, $problem->status);
        }
    }

    public static function blockedInvitations(): iterable
    {
        yield 'expired' => ['pending', null, 410];
        yield 'already linked to another identity' => ['accepted', WireFixture::ROLE, 409];
        yield 'authenticated identity retry reconciles regardless of email' => ['accepted', WireFixture::ACTOR, 200];
    }
}
