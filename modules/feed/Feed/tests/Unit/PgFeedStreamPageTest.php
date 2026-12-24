<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Tests\Unit;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\SafeTenantRuntime;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\Feed\Contracts\FeedContext;
use FlexCrm\Modules\Feed\Domain\FeedCursor;
use FlexCrm\Modules\Feed\Infrastructure\Repositories\FeedDatabase;
use FlexCrm\Modules\Feed\Infrastructure\Repositories\PgFeedStream;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use PHPUnit\Framework\TestCase;
use stdClass;

final class PgFeedStreamPageTest extends TestCase
{
    private const string ACCOUNT_ID = '0194f3a0-1000-7000-8000-000000000001';

    private const string COMPANY_ID = '0194f3a0-2000-7000-8000-000000000002';

    private const string ACTOR_ID = '0194f3a0-3000-7000-8000-000000000003';

    public function testPageUsesDistinctCompanyEqualityLateralAndHoldingAllGate(): void
    {
        $capturedSql = null;
        $capturedBindings = null;

        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())
            ->method('select')
            ->with(
                self::callback(static function (string $sql) use (&$capturedSql): bool {
                    $capturedSql = $sql;

                    return true;
                }),
                self::callback(static function (array $bindings) use (&$capturedBindings): bool {
                    $capturedBindings = $bindings;

                    return true;
                }),
                false,
            )
            ->willReturn([
                self::row('sticky_mandatory_ack', '0194f3a0-9000-7000-8000-000000000001', '2026-12-05T10:00:00Z'),
                self::row('items', '0194f3a0-9000-7000-8000-000000000002', '2026-12-05T09:00:00Z'),
                self::row('items', '0194f3a0-9000-7000-8000-000000000003', '2026-12-05T08:00:00Z'),
                self::row('items', '0194f3a0-9000-7000-8000-000000000004', '2026-12-05T07:00:00Z'),
            ]);

        $stream = new PgFeedStream($this->feedDatabase($connection));
        $page = $stream->page($this->access(), null, 2);

        self::assertIsString($capturedSql);
        self::assertStringContainsString('SELECT DISTINCT company_id', $capturedSql);
        self::assertStringContainsString("current_setting('flexcrm.visible_company_ids', true)", $capturedSql);
        self::assertStringContainsString('JOIN LATERAL (', $capturedSql);
        self::assertStringContainsString('WHERE e.company_id = scope.company_id', $capturedSql);
        self::assertStringContainsString("current_setting('flexcrm.company_mode', true) = 'holding_all'", $capturedSql);
        self::assertStringContainsString('AND e.company_id IS NULL', $capturedSql);
        self::assertStringContainsString("SELECT 'sticky_mandatory_ack'", $capturedSql);
        self::assertSame([self::ACTOR_ID, 3, 3, 3], $capturedBindings);

        self::assertCount(1, $page['sticky_mandatory_ack']);
        self::assertCount(2, $page['items']);
        self::assertSame(
            FeedCursor::encode('2026-12-05T08:00:00Z', '0194f3a0-9000-7000-8000-000000000003'),
            $page['next_cursor'],
        );
    }

    public function testPageWithCursorBindsCursorOnBothBranchesAndOmitsStickies(): void
    {
        $cursor = FeedCursor::encode('2026-12-05T08:00:00Z', '0194f3a0-9000-7000-8000-000000000003');
        $capturedSql = null;
        $capturedBindings = null;

        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())
            ->method('select')
            ->with(
                self::callback(static function (string $sql) use (&$capturedSql): bool {
                    $capturedSql = $sql;

                    return true;
                }),
                self::callback(static function (array $bindings) use (&$capturedBindings): bool {
                    $capturedBindings = $bindings;

                    return true;
                }),
                false,
            )
            ->willReturn([
                self::row('items', '0194f3a0-9000-7000-8000-000000000004', '2026-12-05T07:00:00Z'),
            ]);

        $stream = new PgFeedStream($this->feedDatabase($connection));
        $page = $stream->page($this->access(), $cursor, 10);

        self::assertIsString($capturedSql);
        self::assertStringNotContainsString("SELECT 'sticky_mandatory_ack'", $capturedSql);
        self::assertStringContainsString('AND (e.published_at, e.post_id) < (?::timestamptz, ?::uuid)', $capturedSql);
        self::assertSame([
            self::ACTOR_ID,
            '2026-12-05T08:00:00.000000+00:00', '0194f3a0-9000-7000-8000-000000000003', 11,
            '2026-12-05T08:00:00.000000+00:00', '0194f3a0-9000-7000-8000-000000000003', 11,
            11,
        ], $capturedBindings);
        self::assertCount(1, $page['items']);
        self::assertNull($page['next_cursor']);
    }

    private function feedDatabase(Connection $connection): FeedDatabase
    {
        $connection->method('transactionLevel')->willReturn(1);
        $manager = $this->createMock(DatabaseManager::class);
        $manager->expects(self::atLeastOnce())->method('connection')->with('pgsql')->willReturn($connection);

        $runtime = (new \ReflectionClass(SafeTenantRuntime::class))->newInstanceWithoutConstructor();
        $guard = new TenantSqlGuard();
        $contextsProp = new \ReflectionProperty(TenantSqlGuard::class, 'contexts');
        $contexts = $contextsProp->getValue($guard);
        $contexts[$connection] = (new \ReflectionClass(ScopeContext::class))->newInstanceWithoutConstructor();

        return new FeedDatabase($manager, $runtime, $guard);
    }

    private function access(): FeedContext
    {
        return new class implements FeedContext {
            public function accountId(): string
            {
                return '0194f3a0-1000-7000-8000-000000000001';
            }

            public function companyId(): ?string
            {
                return '0194f3a0-2000-7000-8000-000000000002';
            }

            public function actorId(): string
            {
                return '0194f3a0-3000-7000-8000-000000000003';
            }

            public function isHoldingAll(): bool
            {
                return false;
            }
        };
    }

    private static function row(string $section, string $postId, string $publishedAt): stdClass
    {
        return (object) [
            'section' => $section,
            'post_id' => $postId,
            'company_id' => self::COMPANY_ID,
            'kind' => 'post',
            'title' => 'Title',
            'body_plain' => 'Body',
            'published_at' => $publishedAt,
            'requires_ack' => false,
            'pinned_until' => null,
        ];
    }
}
