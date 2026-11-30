<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\OrgStructure;

use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireInTransactionException;
use FlexChassis\Wire\Client\WireTransportInterface;
use FlexChassis\Wire\Tests\Support\WireFixture;
use FlexCrm\Modules\OrgStructure\Application\MemberRemovalService;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgConnectionResolver;
use FlexCrm\Modules\OrgStructure\Infrastructure\Wire\ControlPlaneIdentityWireClient;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgHttpContext;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgLocalPolicy;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgProblem;
use Illuminate\Container\Container;
use Illuminate\Database\SQLiteConnection;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 5).'/packages/wire/tests/Support/WireFixture.php';

#[Group('unit')]
final class MemberRemovalRevocationTest extends TestCase
{
    public function test_wire_client_refuses_to_send_while_any_connection_is_in_transaction(): void
    {
        $database = new SQLiteConnection(new PDO('sqlite::memory:'));
        $protocol = (new WireFixture())->protocol();
        $transport = $this->createMock(WireTransportInterface::class);
        $transport->expects(self::never())->method('send');
        $wire = new ControlPlaneIdentityWireClient(new WireClient($protocol, $transport, static fn (): array => [$database]), $protocol->headers);

        $this->expectException(WireInTransactionException::class);
        $database->transaction(static fn () => $wire->issueInvitation([], WireFixture::OPERATION_ID, []));
    }

    public function test_committed_local_removal_blocks_authorization_even_without_control_plane(): void
    {
        $database = new SQLiteConnection(new PDO('sqlite::memory:'));
        $database->statement("ATTACH DATABASE ':memory:' AS org");
        $database->statement('CREATE TABLE org.org_users (id TEXT PRIMARY KEY, status TEXT, seat_state TEXT, deleted_at TEXT)');
        $database->table('org.org_users')->insert(['id' => WireFixture::ACTOR, 'status' => 'active', 'seat_state' => 'active']);
        $connections = new PgConnectionResolver($database);
        $boundary = new OrgHttpContext(new Container(), $this->createStub(OrgTransactionPort::class), $connections, new OrgLocalPolicy($connections));
        $actor = new OrgActorContext(WireFixture::ACCOUNT, WireFixture::COMPANY, 'scoped', WireFixture::ACTOR, WireFixture::ROLE);
        $boundary->assertActive($actor);
        $changed = $database->transaction(static fn () => $database->table('org.org_users')->where('id', WireFixture::ACTOR)
            ->update(['status' => 'removed', 'seat_state' => 'deactivated']));
        self::assertSame(1, $changed);
        self::assertSame('t:'.WireFixture::ACCOUNT.':user:'.WireFixture::ACTOR.':state',
            MemberRemovalService::userStateCacheKey(WireFixture::ACCOUNT, WireFixture::ACTOR));

        try {
            $boundary->assertActive($actor);
            self::fail('Removed membership passed authorization.');
        } catch (OrgProblem $problem) {
            self::assertSame(403, $problem->status);
            self::assertSame('membership_revoked', $problem->errorCode);
        }
    }
}
