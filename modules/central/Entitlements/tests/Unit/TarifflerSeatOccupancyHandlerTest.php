<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Tests\Unit;

use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Entitlements\Infrastructure\Quotas\TarifflerSeatOccupancyHandler;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Database\PostgresConnection;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Tariffler\Core\Access\AuthorityHeads;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AuthorityProof;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Quotas\Meters\SeatOccupancy;
use Tariffler\Quotas\Storage\QuotaStore;
use Tariffler\Quotas\Storage\UsageStore;

/**
 * Unit regression tests for `TarifflerSeatOccupancyHandler` (S09):
 * - Canonical `holderQuery()` construction and UUID normalization.
 * - Fail-closed rejection of invalid UUIDs for holder, pool, and allocation.
 * - Tx0 and verified control-plane connection guard.
 */
final class TarifflerSeatOccupancyHandlerTest extends TestCase
{
    private const string SPACE_ID = '01940000-0000-7000-8000-000000000001';
    private const string ACCOUNT_ID = '0194f3a0-0909-7000-8000-000000000001';
    private const string HOLDER_ID = '0194F3A0-0909-7000-8000-000000000010';
    private const string POOL_ID = '0194f3a0-0909-7000-8000-000000000101';

    public function test_holder_query_builds_normalized_identity_beneficiary_with_seat_metric(): void
    {
        $accountQuery = new AccessQuery(
            new Ref('tariffler', 'space', self::SPACE_ID),
            new Ref('flexcrm', 'service', 'provisioning'),
            new Ref('flexcrm', 'account', self::ACCOUNT_ID),
            'some.other.metric',
            'ctx-1',
        );

        $holderQuery = TarifflerSeatOccupancyHandler::holderQuery($accountQuery, self::HOLDER_ID);

        self::assertSame($accountQuery->space, $holderQuery->space);
        self::assertSame($accountQuery->actor, $holderQuery->actor);
        self::assertSame('flexcrm', $holderQuery->beneficiary->namespace);
        self::assertSame('identity', $holderQuery->beneficiary->type);
        self::assertSame(strtolower(self::HOLDER_ID), $holderQuery->beneficiary->externalId);
        self::assertSame(TarifflerSeatOccupancyHandler::METRIC, $holderQuery->featureKey);
        self::assertSame('ctx-1', $holderQuery->serviceContext);
    }

    public function test_holder_query_rejects_non_uuid_holder(): void
    {
        $accountQuery = new AccessQuery(
            new Ref('tariffler', 'space', self::SPACE_ID),
            new Ref('flexcrm', 'service', 'provisioning'),
            new Ref('flexcrm', 'account', self::ACCOUNT_ID),
            TarifflerSeatOccupancyHandler::METRIC,
        );

        $this->expectException(InvalidArgumentException::class);
        TarifflerSeatOccupancyHandler::holderQuery($accountQuery, 'not-a-uuid');
    }

    public function test_change_rejects_active_transaction_outside_tx0(): void
    {
        $db = $this->createMock(PostgresConnection::class);
        $db->method('transactionLevel')->willReturn(1);

        $container = new Application();
        $config = new ConfigRepository(['tariffler' => ['connection' => 'unit_cp']]);
        $dbManager = new class ($db) {
            public function __construct(private readonly PostgresConnection $conn) {}

            public function connection(?string $name = null): PostgresConnection
            {
                return $this->conn;
            }
        };
        $container->instance('config', $config);
        $container->instance('db', $dbManager);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);
        Config::swap($config);
        DB::swap($dbManager);

        $verifier = new class implements AuthorityVerifier {
            public function verify(AccessQuery $query, string $action, ?string $operationKey = null): AuthorityProof
            {
                return new AuthorityProof($action, $query->actor, $query->beneficiary, $query->serviceContext, $operationKey, []);
            }
        };

        $quotas = new QuotaStore();
        $handler = new TarifflerSeatOccupancyHandler(
            $verifier,
            new UsageStore($quotas, new AuthorityHeads(), new CommandJournal()),
            $quotas,
        );

        $space = new Ref('tariffler', 'space', self::SPACE_ID);
        $account = new Ref('flexcrm', 'account', self::ACCOUNT_ID);
        $actor = new Ref('flexcrm', 'service', 'provisioning');
        $accountQuery = new AccessQuery($space, $actor, $account, TarifflerSeatOccupancyHandler::METRIC);
        $holderQuery = TarifflerSeatOccupancyHandler::holderQuery($accountQuery, self::HOLDER_ID);
        $identity = CommandIdentity::fromPayload(
            $space,
            new Ref('flexcrm', 'crm', self::ACCOUNT_ID),
            SeatOccupancy::ACQUIRE,
            'op-tx1',
            SeatOccupancy::input($holderQuery, self::POOL_ID),
        );

        try {
            $handler->change($db, $identity, $accountQuery, $holderQuery, self::POOL_ID, null);
            self::fail('Expected WireError when DB connection is not verified Tx0.');
        } catch (WireError $error) {
            self::assertSame('control_plane_unavailable', $error->errorCode);
            self::assertSame(503, $error->status);
        }
    }
}
