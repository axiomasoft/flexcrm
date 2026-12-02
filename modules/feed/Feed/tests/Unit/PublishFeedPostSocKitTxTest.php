<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Tests\Unit;

use FlexChassis\Kernel\Ports\TariffGatePort;
use FlexChassis\Kernel\Scope\{SchemaSearchPath, ScopeContext, ScopeMode, TenantBindingExpectation};
use FlexChassis\Runtime\{ConnectionHygiene, SafeTenantRuntime, TenantSqlGuard};
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Server\{AuthzSnapshot, WireCall};
use FlexChassis\Wire\Signing\{WireContext, WireHeaderConfig};
use FlexChassis\Wire\Testing\{ContractDouble, DoubleServer};
use FlexChassis\Wire\Tests\Support\WireFixture as F;
use FlexChassis\Wire\{WireOperation, WireProtocol, WireResult};
use FlexCrm\Modules\Feed\Application\Actions\PublishFeedPostAction;
use FlexCrm\Modules\Feed\Application\Ports\{FeedEntitlements, FeedEvents, FeedPublication, FeedTransaction};
use FlexCrm\Modules\Feed\Application\Services\AnnouncementReminders;
use FlexCrm\Modules\Feed\Contracts\{CompanyFeedStorePort, FeedPost};
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use FlexCrm\Modules\Feed\Domain\ValueObjects\FeedRichDocument;
use FlexCrm\Modules\Feed\Infrastructure\FeedWorkerScope;
use FlexCrm\Modules\Feed\Infrastructure\Jobs\FeedAnnouncementFanoutJob;
use FlexCrm\Modules\Feed\Infrastructure\Outbox\SckOutboxRelay;
use FlexCrm\Modules\Feed\Infrastructure\Repositories\FeedDatabase;
use FlexCrm\Modules\Feed\Infrastructure\SocKit\{FeedPanelProvider, SocKitGate, SocKitPostStore};
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\{Connection, DatabaseManager};
use Illuminate\Foundation\Application;
use LogicException;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use SocKit\Operations\{OperationHandles, Operations};
use SocKit\Posts\Posts;

require_once dirname(__DIR__, 5).'/packages/wire/tests/Support/WireFixture.php';

final class PublishFeedPostSocKitTxTest extends TestCase
{
    public function testPublishExecutesTx1OutsideOuterTransactionAndTx2Inside(): void
    {
        $access = $this->access();
        $post = new FeedPost(
            Uuid::uuid7()->toString(),
            'post',
            'Release notes',
            'Pure SocKit body without Chatom',
            'company.feed',
            $access->companyId(),
            null,
            false,
        );
        $sockitPostId = Uuid::uuid7()->toString();
        $timeline = [];

        $tx = new class($timeline) implements FeedTransaction {
            public bool $open = false;

            /** @param list<string> $timeline */
            public function __construct(private array &$timeline) {}

            public function run(ScopeContext $scope, \Closure $work): mixed
            {
                $this->open = true;
                $this->timeline[] = 'tx2_begin';
                try {
                    return $work();
                } finally {
                    $this->open = false;
                    $this->timeline[] = 'tx2_commit';
                }
            }
        };

        $store = $this->createMock(CompanyFeedStorePort::class);
        $store->method('driver')->willReturn('sockit');
        $store->expects(self::once())->method('publish')->willReturnCallback(
            function () use ($tx, $sockitPostId, &$timeline): string {
                self::assertFalse($tx->open, 'Tx1 SocKit publication must execute outside Tx2.');
                $timeline[] = 'tx1_sockit_publish';

                return $sockitPostId;
            },
        );

        $publication = $this->createMock(FeedPublication::class);
        $publication->expects(self::once())->method('add')->with(
            $access,
            $post,
            'sockit',
            $sockitPostId,
            FeedRichDocument::fromPlainText('Pure SocKit body without Chatom')->toArray(),
        )->willReturnCallback(static function () use ($tx, &$timeline): void {
            self::assertTrue($tx->open);
            $timeline[] = 'tx2_projection';
        });

        $events = $this->createMock(FeedEvents::class);
        $events->expects(self::once())->method('published')->with($access, $post)->willReturnCallback(
            static function () use ($tx, &$timeline): void {
                self::assertTrue($tx->open);
                $timeline[] = 'tx2_outbox_event';
            },
        );

        $action = new PublishFeedPostAction(
            $tx,
            $store,
            $publication,
            $this->createStub(FeedEntitlements::class),
            new AnnouncementReminders($tx, $this->createStub(\FlexCrm\Modules\Feed\Application\Ports\AnnouncementTargets::class),
                $this->createStub(\FlexCrm\Modules\Feed\Application\Ports\ReminderWakeupPort::class),
                $this->createStub(FeedEntitlements::class)),
            $events,
        );

        $result = $action->handle($access, $post);

        self::assertSame(['post_id' => $post->id], $result);
        self::assertSame(['tx1_sockit_publish', 'tx2_begin', 'tx2_projection', 'tx2_outbox_event', 'tx2_commit'], $timeline);
    }

    public function testSocKitPostStoreRejectsOpenDatabaseTransaction(): void
    {
        $conn = $this->createStub(Connection::class);
        $conn->method('transactionLevel')->willReturn(1);
        $db = $this->createStub(DatabaseManager::class);
        $db->method('connection')->willReturn($conn);

        $app = new Application();
        $store = new SocKitPostStore(
            new Posts($app, new Operations($app)),
            (new \ReflectionClass(OperationHandles::class))->newInstanceWithoutConstructor(),
            $db,
            $this->createStub(FeedPublication::class),
        );
        $access = $this->access();
        $post = new FeedPost(Uuid::uuid7()->toString(), 'post', 'Blocked', 'Body', 'company.feed', $access->companyId(), null, false);

        self::assertSame('sockit', $store->driver());
        $this->expectException(LogicException::class);
        $store->publish($access, $post);
    }

    public function testSckOutboxRelayIsIdempotentAcrossRepeatedRuns(): void
    {
        $access = $this->access();
        $postId = Uuid::uuid7()->toString();
        $outboxRowId = Uuid::uuid7()->toString();
        $eventId = Uuid::uuid7()->toString();

        $outboxRow = (object) [
            'outbox_id' => $outboxRowId,
            'event_id' => $eventId,
            'envelope' => json_encode(['event_type' => 'posts.published'], JSON_THROW_ON_ERROR),
            'deliveries' => '{}',
            'sockit_post_id' => $postId,
            'host_type' => 'company',
            'host_key' => $access->companyId(),
            'author_ref' => 'user:'.$access->actorId(),
            'body' => 'Relay body',
            'published_at' => '2026-06-03T12:00:00Z',
        ];
        $metaInserted = [];

        $txLevel = 0;
        $conn = $this->createMock(Connection::class);
        $conn->method('transactionLevel')->willReturnCallback(static function () use (&$txLevel): int {
            return $txLevel;
        });
        $conn->method('beginTransaction')->willReturnCallback(static function () use (&$txLevel): void {
            ++$txLevel;
        });
        $conn->method('commit')->willReturnCallback(static function () use (&$txLevel): void {
            --$txLevel;
        });
        $conn->method('rollBack')->willReturnCallback(static function () use (&$txLevel): void {
            if ($txLevel > 0) {
                --$txLevel;
            }
        });
        $conn->method('statement')->willReturn(true);
        $conn->method('select')->willReturnCallback(static fn () => [$outboxRow]);
        $conn->method('affectingStatement')->willReturnCallback(static function (string $sql) use (&$metaInserted, $postId): int {
            if (str_contains($sql, 'INSERT INTO social.feed_post_meta')) {
                if (isset($metaInserted[$postId])) {
                    return 0;
                }
                $metaInserted[$postId] = true;

                return 1;
            }

            return 1;
        });
        $conn->method('insert')->willReturn(true);
        $conn->method('selectOne')->willReturnCallback(static function (string $sql) use ($eventId): object {
            return str_contains($sql, 'binding_ok')
                ? (object) ['binding_ok' => true, 'backend_pid' => 1]
                : (object) ['event_id' => $eventId, 'created_at' => '2026-06-03T12:00:00Z'];
        });
        $builder = $this->createStub(\Illuminate\Database\Query\Builder::class);
        $builder->method('where')->willReturnSelf();
        $builder->method('update')->willReturnCallback(static function (array $values) use ($outboxRow): int {
            $outboxRow->deliveries = $values['deliveries'];

            return 1;
        });
        $conn->method('table')->willReturn($builder);

        $dbManager = $this->createStub(DatabaseManager::class);
        $dbManager->method('connection')->willReturn($conn);
        $dbManager->method('getConnections')->willReturn([]);
        $guard = new TenantSqlGuard();
        $runtime = new SafeTenantRuntime(new ConnectionHygiene($dbManager), $guard);
        $feedDb = new FeedDatabase($dbManager, $runtime, $guard);
        $tx = new class($guard, $conn) implements FeedTransaction {
            public function __construct(private TenantSqlGuard $guard, private Connection $conn) {}

            public function run(ScopeContext $scope, \Closure $work): mixed
            {
                $this->conn->beginTransaction();
                try {
                    return $this->guard->within($this->conn, $scope, $work);
                } finally {
                    $this->conn->commit();
                }
            }
        };

        $relay = new SckOutboxRelay($feedDb, $tx, new FeedWorkerScope());

        self::assertSame(1, $relay->relayBatch($access->scope));
        self::assertCount(1, $metaInserted);
        self::assertSame(0, $relay->relayBatch($access->scope));
        self::assertCount(1, $metaInserted);
    }

    public function testSckOutboxRelayFiltersDeliveriesInSqlAndPreservesCanonicalAnnouncementMetadata(): void
    {
        $access = $this->access();
        $canonicalPostId = Uuid::uuid7()->toString();
        $sockitPostId = Uuid::uuid7()->toString();
        $outboxRowId = Uuid::uuid7()->toString();
        $eventId = Uuid::uuid7()->toString();

        $outboxRow = (object) [
            'outbox_id' => $outboxRowId,
            'event_id' => $eventId,
            'envelope' => json_encode(['event_type' => 'posts.published'], JSON_THROW_ON_ERROR),
            'deliveries' => '{}',
            'outbox_kind' => 'flexcrm.announcements',
            'sockit_post_id' => $sockitPostId,
            'host_type' => 'company',
            'host_key' => $access->companyId(),
            'surface_kind' => 'flexcrm.announcements',
            'author_ref' => 'user:'.$access->actorId(),
            'body' => 'Mandatory announcement',
            'published_at' => '2026-06-03T12:00:00Z',
            'receipt_command_key' => $canonicalPostId,
            'bound_post_id' => null,
        ];

        $capturedSql = '';
        $metaBindings = [];
        $targetsEnrolled = false;
        $txLevel = 0;
        $conn = $this->createMock(Connection::class);
        $conn->method('transactionLevel')->willReturnCallback(static fn (): int => $txLevel);
        $conn->method('beginTransaction')->willReturnCallback(static function () use (&$txLevel): void {
            ++$txLevel;
        });
        $conn->method('commit')->willReturnCallback(static function () use (&$txLevel): void {
            --$txLevel;
        });
        $conn->method('rollBack')->willReturnCallback(static function () use (&$txLevel): void {
            if ($txLevel > 0) {
                --$txLevel;
            }
        });
        $conn->method('statement')->willReturn(true);
        $conn->method('select')->willReturnCallback(static function (string $sql) use (&$capturedSql, $outboxRow): array {
            $capturedSql = $sql;

            return [$outboxRow];
        });
        $conn->method('affectingStatement')->willReturnCallback(static function (string $sql, array $bindings) use (&$metaBindings): int {
            if (str_contains($sql, 'INSERT INTO social.feed_post_meta')) {
                $metaBindings = $bindings;
            }

            return 1;
        });
        $conn->method('insert')->willReturnCallback(static function (string $sql) use (&$targetsEnrolled): bool {
            if (str_contains($sql, 'INSERT INTO social.feed_announcement_targets')) {
                $targetsEnrolled = true;
            }

            return true;
        });
        $conn->method('selectOne')->willReturnCallback(static fn (string $sql): object => str_contains($sql, 'binding_ok')
            ? (object) ['binding_ok' => true, 'backend_pid' => 1]
            : (object) ['event_id' => $eventId, 'created_at' => '2026-06-03T12:00:00Z']);
        $builder = $this->createStub(\Illuminate\Database\Query\Builder::class);
        $builder->method('where')->willReturnSelf();
        $builder->method('update')->willReturn(1);
        $conn->method('table')->willReturn($builder);

        $dbManager = $this->createStub(DatabaseManager::class);
        $dbManager->method('connection')->willReturn($conn);
        $dbManager->method('getConnections')->willReturn([]);
        $guard = new TenantSqlGuard();
        $feedDb = new FeedDatabase($dbManager, new SafeTenantRuntime(new ConnectionHygiene($dbManager), $guard), $guard);
        $tx = new class($guard, $conn) implements FeedTransaction {
            public function __construct(private TenantSqlGuard $guard, private Connection $conn) {}

            public function run(ScopeContext $scope, \Closure $work): mixed
            {
                $this->conn->beginTransaction();
                try {
                    return $this->guard->within($this->conn, $scope, $work);
                } finally {
                    $this->conn->commit();
                }
            }
        };

        $relay = new SckOutboxRelay($feedDb, $tx, new FeedWorkerScope());
        self::assertSame(1, $relay->relayBatch($access->scope));
        self::assertStringContainsString('jsonb_exists', $capturedSql);
        self::assertLessThan(strpos($capturedSql, 'ORDER BY'), strpos($capturedSql, 'jsonb_exists'));
        self::assertSame($canonicalPostId, $metaBindings[0]);
        self::assertSame('announcement', $metaBindings[5]);
        self::assertTrue($metaBindings[6]);
        self::assertSame($sockitPostId, $metaBindings[9]);
        self::assertTrue($targetsEnrolled);
    }

    public function testSocKitGateReportsDriverSockitAndG5AndG6Ready(): void
    {
        $conn = $this->createStub(Connection::class);
        $conn->method('transactionLevel')->willReturn(0);
        $db = $this->createStub(DatabaseManager::class);
        $db->method('connection')->willReturn($conn);

        $container = new Container();
        $store = $this->createStub(CompanyFeedStorePort::class);
        $store->method('driver')->willReturn('sockit');
        $container->instance(CompanyFeedStorePort::class, $store);

        $artisan = $this->createStub(Kernel::class);
        $artisan->method('call')->willReturnCallback(static function ($command, $args, $output): int {
            $output->writeln(json_encode(['status' => 'ready', 'panel' => FeedPanelProvider::ID], JSON_THROW_ON_ERROR));

            return 0;
        });

        $gate = new SocKitGate(new Repository(['sockit' => ['storage' => ['rls_mode' => 'enforced']]]), $db, $container, $artisan);
        $report = $gate->inspect();

        self::assertTrue($report['gates']['G5']['passed']);
        self::assertTrue($report['gates']['G6']['passed']);
    }

    public function testFeedAnnouncementFanoutJobSplitsMoreThanFiftyRecipientsIntoMaxFiftyChunks(): void
    {
        $scope = $this->access()->scope;
        $postId = Uuid::uuid7()->toString();
        $sourceEventId = Uuid::uuid7()->toString();

        $allUsers = [];
        for ($i = 1; $i <= 120; ++$i) {
            $allUsers[] = (object) ['user_id' => sprintf('0194f3a3-0000-7000-8000-%012d', $i)];
        }

        $txLevel = 0;
        $conn = $this->createStub(Connection::class);
        $conn->method('transactionLevel')->willReturnCallback(static function () use (&$txLevel): int {
            return $txLevel;
        });
        $conn->method('beginTransaction')->willReturnCallback(static function () use (&$txLevel): void {
            ++$txLevel;
        });
        $conn->method('commit')->willReturnCallback(static function () use (&$txLevel): void {
            --$txLevel;
        });
        $conn->method('rollBack')->willReturnCallback(static function () use (&$txLevel): void {
            if ($txLevel > 0) {
                --$txLevel;
            }
        });
        $conn->method('statement')->willReturn(true);
        $conn->method('selectOne')->willReturn((object) ['binding_ok' => true, 'backend_pid' => 1]);
        $conn->method('select')->willReturnCallback(static function (string $sql, array $bindings) use ($allUsers): array {
            if (count($bindings) === 3) {
                return array_slice($allUsers, 0, $bindings[2]);
            }
            $after = $bindings[2];
            $limit = $bindings[3];
            $filtered = array_values(array_filter($allUsers, static fn (object $row): bool => $row->user_id > $after));

            return array_slice($filtered, 0, $limit);
        });
        $db = $this->createStub(DatabaseManager::class);
        $db->method('connection')->willReturn($conn);
        $db->method('getConnections')->willReturn([]);

        $tariffs = $this->createStub(TariffGatePort::class);
        $tariffs->method('limitFor')->willReturn('50');

        $fixture = new F();
        $feedHeaders = new WireHeaderConfig('FlexCrm', 'feed', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central', signatureSuffix: 'Context-Sig');
        $msgProtocol = new WireProtocol(
            new WireHeaderConfig('FlexCrm', 'messenger', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central', signatureSuffix: 'Context-Sig'),
            $fixture,
            static fn (): int => F::NOW,
        );
        $feedProtocol = new WireProtocol($feedHeaders, $fixture, static fn (): int => F::NOW);
        $identity = WireContext::fromClaims(
            array_replace(F::claims(), ['issuer_cell' => 'feed', 'audience_cell' => 'messenger']),
            $feedHeaders,
        );

        $chunkSizes = [];
        $double = new ContractDouble(new DoubleServer(
            $msgProtocol,
            new WireOperation(FeedAnnouncementFanoutJob::OPERATION, 'POST', FeedAnnouncementFanoutJob::PATH),
            static function (WireCall $call) use (&$chunkSizes): WireResult {
                $count = count($call->payload()->items);
                $chunkSizes[] = $count;

                return WireResult::applied((object) ['accepted' => $count]);
            },
        ));

        $job = new FeedAnnouncementFanoutJob(
            $db,
            $tariffs,
            new ConnectionHygiene($db),
            new WireClient($feedProtocol, $double, static fn (): array => []),
            static fn (): WireContext => $identity,
        );

        $total = $job->handle($scope, $postId, $sourceEventId);
        self::assertSame(120, $total);
        self::assertSame([50, 50, 20], $chunkSizes);

        $event = (new \FlexChassis\Outbox\Writer\OutboxWriter())->buildEnvelope(
            eventId: $sourceEventId,
            eventType: 'soc.post.published',
            producerCell: 'feed',
            routingScope: 'intra_account',
            accountId: $scope->accountId,
            scopeId: $scope->scopeId,
            originScopeType: 'company',
            originScopeId: (string) $scope->scopeId,
            actorType: 'system',
            actorId: null,
            activeRoleId: null,
            orderingKey: 'soc:post:'.$postId,
            orderingSeq: 1,
            revision: 1,
            traceparent: null,
            payload: [
                'post_id' => $postId,
                'kind' => 'announcement',
                'requires_ack' => true,
                'is_mandatory_immediate' => true,
            ],
        );
        $consumer = new \FlexCrm\Modules\Feed\Infrastructure\Outbox\FeedEventConsumer(
            new FeedWorkerScope(),
            $this->createStub(FeedTransaction::class),
            $this->createStub(\FlexCrm\Modules\Feed\Application\Ports\AnnouncementTargets::class),
            $this->createStub(FeedEvents::class),
            $this->createStub(\FlexCrm\Modules\Feed\Application\Ports\ActivityStream::class),
            $tariffs,
            $job,
        );
        $vars = [
            'FLEXCRM_FEED_ACCOUNT_ID' => $scope->accountId,
            'FLEXCRM_FEED_TENANT_INCARNATION' => 'v1',
            'FLEXCRM_FEED_TENANT_RESOURCE_REF' => 'test',
            'FLEXCRM_FEED_TENANT_RECOVERY_GENERATION' => '1',
        ];
        $prev = [];
        foreach ($vars as $k => $v) {
            $prev[$k] = getenv($k);
            putenv($k.'='.$v);
        }
        try {
            $consumer->handle(new \FlexChassis\Outbox\Contracts\ConsumedDelivery(
                Uuid::uuid7()->toString(), '', $sourceEventId, '', 'test', null, 1, 0, $event,
            ));
        } finally {
            foreach ($prev as $k => $v) {
                putenv($v === false ? $k : $k.'='.$v);
            }
        }
        self::assertSame([50, 50, 20, 50, 50, 20], $chunkSizes);
    }

    private function access(): FeedAccess
    {
        $company = Uuid::uuid7()->toString();
        $scope = new ScopeContext(
            'flexcrm',
            Uuid::uuid7()->toString(),
            'v1',
            $company,
            ScopeMode::Scoped,
            [$company],
            Uuid::uuid7()->toString(),
            Uuid::uuid7()->toString(),
            SchemaSearchPath::from(['comms', 'social', 'audit', 'ext', 'pg_temp']),
            activeRoleSlug: 'company_owner',
            scopeGucNoun: 'company',
            binding: new TenantBindingExpectation('resource', 'v1'),
        );

        return new FeedAccess($scope, ['soc.post.publish_company', 'soc.post.acknowledge']);
    }
}
