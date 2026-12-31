<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sites\Tests\Unit;

use FlexCMS\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Modules\Sites\Application\Actions\ActivateSiteReleaseAction;
use FlexCrm\Modules\Sites\Application\Ports\PublicSitePublisherPort;
use FlexCrm\Modules\Sites\Infrastructure\Publishing\NullPublicSitePublisher;
use FlexCrm\Modules\Sites\Infrastructure\Queue\SiteReleaseWorker;
use FlexCrm\Modules\Sites\Infrastructure\Repositories\PublishSiteRepository;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PublicSitePublisherPortTest extends TestCase
{
    #[Test]
    public function nullPublisherReturnsDeterministicLocalReceipts(): void
    {
        $publisher = new NullPublicSitePublisher();
        self::assertInstanceOf(PublicSitePublisherPort::class, $publisher);

        $published = $publisher->publishRelease('comp-1', 'site-1', 'rel-2', 'sha256:abc', ['blocks' => []]);
        self::assertSame('crm_sites_local', $published['target']);
        self::assertSame('rel-2', $published['releaseId']);
        self::assertSame('sha256:abc', $published['manifestDigest']);
        self::assertTrue($published['published']);

        $activated = $publisher->activateRelease('comp-1', 'site-1', 'rel-2', 'rel-1');
        self::assertSame('crm_sites_local', $activated['target']);
        self::assertSame('rel-2', $activated['releaseId']);
        self::assertSame('rel-1', $activated['previousReleaseId']);
        self::assertTrue($activated['activated']);
    }

    #[Test]
    public function siteReleaseWorkerAndActivateActionInvokePublisherPortPostCommit(): void
    {
        $events = [];
        $publisher = new class($events) implements PublicSitePublisherPort {
            /** @param list<array<string, mixed>> $events */
            public function __construct(private array &$events) {}

            public function publishRelease(string $companyId, string $siteId, string $releaseId, string $manifestDigest, array $releasePayload = []): array
            {
                $this->events[] = ['op' => 'publish', 'companyId' => $companyId, 'siteId' => $siteId, 'releaseId' => $releaseId, 'manifestDigest' => $manifestDigest];

                return ['target' => 'test', 'releaseId' => $releaseId, 'manifestDigest' => $manifestDigest, 'published' => true];
            }

            public function activateRelease(string $companyId, string $siteId, string $releaseId, ?string $previousReleaseId = null): array
            {
                $this->events[] = ['op' => 'activate', 'companyId' => $companyId, 'siteId' => $siteId, 'releaseId' => $releaseId, 'previousReleaseId' => $previousReleaseId];

                return ['target' => 'test', 'releaseId' => $releaseId, 'previousReleaseId' => $previousReleaseId, 'activated' => true];
            }
        };

        $expectedDigest = hash('sha256', (new JcsCanonicalizer())->canonicalize(json_encode([
            'schema' => 'sites.release.manifest.v1',
            'siteId' => 'site-1',
            'pages' => [],
        ], JSON_THROW_ON_ERROR)));

        $db = self::createStub(ConnectionInterface::class);
        $db->method('transaction')->willReturnCallback(static fn (callable $fn): mixed => $fn($db));
        $db->method('select')->willReturn([]);
        $db->method('selectOne')->willReturnCallback(static function (string $sql) use ($expectedDigest): ?object {
            if (str_contains($sql, 'FROM sites.releases')) {
                return (object) [
                    'id' => 'rel-2',
                    'releaseNo' => 2,
                    'manifestDigest' => $expectedDigest,
                    'publishedAt' => '2026-12-31T00:00:00Z',
                    'operationId' => 'op-1',
                ];
            }
            if (str_contains($sql, 'FROM sites.store_bindings')) {
                return null;
            }

            return (object) [
                'id' => 'site-1',
                'hostname' => 'example.test',
                'domainClaimId' => 'claim-1',
                'activeReleaseId' => 'rel-1',
                'version' => 3,
            ];
        });
        $db->method('update')->willReturn(1);
        $db->method('statement')->willReturn(true);

        $repo = new PublishSiteRepository($db);

        $worker = new SiteReleaseWorker($repo, null, $publisher);
        $worker->handle([
            'companyId' => 'comp-1',
            'siteId' => 'site-1',
            'releaseId' => 'rel-2',
            'operationId' => 'op-1',
            'expectedVersion' => 3,
        ], db: $db);

        self::assertCount(2, $events);
        self::assertSame('publish', $events[0]['op']);
        self::assertSame('rel-2', $events[0]['releaseId']);
        self::assertSame('activate', $events[1]['op']);
        self::assertSame('rel-1', $events[1]['previousReleaseId']);

        $events = [];
        $activate = new ActivateSiteReleaseAction($repo, null, $publisher);
        $activate->execute('comp-1', 'site-1', 'rel-2', 3, 'rollback-test', db: $db);

        self::assertCount(1, $events);
        self::assertSame('activate', $events[0]['op']);
        self::assertSame('rel-2', $events[0]['releaseId']);
        self::assertSame('rel-1', $events[0]['previousReleaseId']);
    }

    #[Test]
    public function portInterfaceContainsZeroFlexCmsImports(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2).'/src/Application/Ports/PublicSitePublisherPort.php');
        self::assertDoesNotMatchRegularExpression('/\buse\s+FlexCMS\\\\/', $source);
        self::assertDoesNotMatchRegularExpression('/\\\\FlexCMS\\\\/', $source);
    }
}
