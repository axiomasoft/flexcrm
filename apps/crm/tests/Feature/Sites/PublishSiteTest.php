<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\Sites;

use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Sites\Application\Actions\BindSiteDomainAction;
use FlexCrm\Modules\Sites\Application\Actions\PreviewSiteReleaseAction;
use FlexCrm\Modules\Sites\Application\Actions\PublishSiteAction;
use FlexCrm\Modules\Sites\Application\Dtos\PublishSiteInput;
use FlexCrm\Modules\Sites\Application\Queries\ReadSiteReleaseOperationQuery;
use FlexCrm\Modules\Sites\Application\Queries\ResolvePublicSiteQuery;
use FlexCrm\Modules\Sites\Infrastructure\Queue\SiteReleaseWorker;
use FlexCrm\Modules\Sites\Infrastructure\Repositories\PublishSiteRepository;
use FlexCrm\Modules\Sites\Infrastructure\Repositories\SavePageRevisionRepository;
use FlexCrm\Modules\Sites\Infrastructure\Vaulter\PublicReleaseMediaClient;
use FlexCrm\Modules\Sites\Presentation\Http\RenderPublicSitePageController;
use Illuminate\Database\PostgresConnection;
use Illuminate\Http\Request;
use PDO;
use PHPUnit\Framework\TestCase;

final class PublishSiteTest extends TestCase
{
    private static ?PostgresConnection $db = null;
    private static string $rootDir = '';

    private string $accountId = '01950000-0000-7000-8000-000000000801';
    private string $companyId = '01950000-0000-7000-8000-000000000811';
    private string $otherCompanyId = '01950000-0000-7000-8000-000000000812';
    private string $actorId = '01950000-0000-7000-8000-000000000821';
    private string $domainClaimId = '01950000-0000-7000-8000-000000000831';
    private string $nodeId = '01950000-0000-7000-8000-000000000841';
    private string $mediaRevisionId = '01950000-0000-7000-8000-000000000851';

    public static function setUpBeforeClass(): void
    {
        if (is_file('/opt/flexcrm/apps/crm/vendor/autoload.php')) {
            require_once '/opt/flexcrm/apps/crm/vendor/autoload.php';
        }
        self::$rootDir = dirname(__DIR__, 5);
        spl_autoload_register(static function (string $class): void {
            $prefix = 'FlexCrm\\Modules\\Sites\\';
            if (str_starts_with($class, $prefix)) {
                $file = self::$rootDir.'/modules/crm/Sites/src/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
                if (is_file($file)) {
                    require_once $file;
                }
            }
        });
        $host = getenv('DB_HOST') ?: 'flexcrm-crmfunc-pg19';
        $port = getenv('DB_PORT') ?: '5432';
        $database = getenv('DB_DATABASE') ?: 'template_flexcrm_v1';
        $user = getenv('DB_USERNAME') ?: 'postgres';
        $password = getenv('DB_PASSWORD') ?: 'postgres';

        $pdo = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', $host, $port, $database), $user, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        self::$db = new PostgresConnection($pdo, $database, '', ['driver' => 'pgsql']);

        $hasReleases = self::$db->scalar("SELECT to_regclass('sites.releases')");
        if ($hasReleases === null) {
            $hasSites = self::$db->scalar("SELECT to_regclass('sites.sites')");
            if ($hasSites === null) {
                $m1 = require self::$rootDir.'/apps/crm/database/migrations/2026_12_18_001081_expand_sites.php';
                $rm1 = new \ReflectionMethod($m1, 'upTenant');
                $rm1->invoke($m1, self::$db, new RlsPolicyBuilder(self::$db, 'crm'));
            }
            $m2 = require self::$rootDir.'/apps/crm/database/migrations/2026_12_18_001082_expand_releases.php';
            $rm2 = new \ReflectionMethod($m2, 'upTenant');
            $rm2->invoke($m2, self::$db, new RlsPolicyBuilder(self::$db, 'crm'));
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::assertNotNull(self::$db);
        self::$db->unprepared('RESET ROLE;');
        self::$db->unprepared("SELECT set_config('flexcrm.company_mode', 'system', false);");
        self::$db->unprepared('TRUNCATE sites.release_pages, sites.releases, sites.page_versions, sites.pages, sites.sites CASCADE;');
        $this->setRuntimeScope($this->companyId);
    }

    protected function tearDown(): void
    {
        if (self::$db !== null) {
            self::$db->unprepared('RESET ROLE;');
        }
        parent::tearDown();
    }

    public function testPublishEndToEndWithMediaGrantPublicHtmlAndDraftIsolation(): void
    {
        $db = self::$db;
        self::assertNotNull($db);

        $siteId = '01950000-0000-7000-8000-000000000901';
        $hostname = 'shop.example.test';
        $this->insertSite($siteId, $hostname);

        $trustedDomains = [
            $hostname => [
                'tenantBinding' => 'acc_test_binding',
                'companyId' => $this->companyId,
                'siteId' => $siteId,
                'domainClaimId' => $this->domainClaimId,
            ],
        ];

        $repo = new PublishSiteRepository($db);
        $bindAction = new BindSiteDomainAction($repo);
        $binding = $bindAction->execute($this->companyId, $siteId, $hostname, 'dns-proof-1', 1, $trustedDomains, $db);
        self::assertSame(2, $binding['version']);
        self::assertSame($this->domainClaimId, $binding['domainClaimId']);

        $pageRepo = new SavePageRevisionRepository($db);
        $home = $pageRepo->createPage($this->companyId, $this->actorId, $siteId, 1, 'Home Title', [
            [
                'id' => 'hero-1',
                'type' => 'hero',
                'props' => [
                    'heading' => 'Welcome Live',
                    'alt' => 'Banner',
                    'media' => ['nodeId' => $this->nodeId, 'revisionId' => $this->mediaRevisionId],
                ],
            ],
        ], null, $db);

        $about = $pageRepo->createPage($this->companyId, $this->actorId, $siteId, 1, 'About Us', [
            ['id' => 'txt-1', 'type' => 'text', 'props' => ['text' => 'Company story']],
        ], null, $db);

        $input = PublishSiteInput::fromRaw($siteId, 2, [
            ['path' => '/', 'pageId' => $home['pageId'], 'revisionNo' => $home['revisionNo']],
            ['path' => '/about', 'pageId' => $about['pageId'], 'revisionNo' => $about['revisionNo']],
        ], true);

        // Preview diff
        $diff = (new PreviewSiteReleaseAction($repo))->execute($this->companyId, $input, $db);
        self::assertSame(['/', '/about'], $diff['addedPaths']);
        self::assertCount(1, $diff['mediaRefs']);

        // Record durable publish intent (202)
        $operationId = '01950000-0000-7000-8000-000000000991';
        $intent = (new PublishSiteAction($repo))->execute($this->companyId, $this->actorId, $input, $operationId, $db);
        self::assertSame('queued', $intent['status']);

        // Before worker switches pointer, public URL must return 404
        $controller = new RenderPublicSitePageController(new ResolvePublicSiteQuery($repo));
        $beforeResp = $controller(Request::create('http://'.$hostname.'/'), $trustedDomains, [], $db);
        self::assertSame(404, $beforeResp->getStatusCode());

        // Worker grants media outside DB transaction and switches pointer + writes outbox
        $mediaClient = new PublicReleaseMediaClient(static fn (array $req): array => [
            'status' => 'granted',
            'grantId' => 'grt_live_001',
            'publicCopyKey' => 'pub_opaque_copy_key_0000000001',
            'digest' => str_repeat('a', 64),
        ]);

        $outboxEvents = [];
        $worker = new SiteReleaseWorker($repo, $mediaClient);
        $switched = $worker->handle(
            [
                'companyId' => $this->companyId,
                'siteId' => $siteId,
                'releaseId' => $intent['releaseId'],
                'operationId' => $operationId,
                'expectedVersion' => 2,
                'mediaRefs' => $intent['mediaRefs'],
            ],
            static function ($conn, array $event) use (&$outboxEvents): void {
                $outboxEvents[] = $event;
            },
            null,
            $db,
        );

        self::assertSame('succeeded', $switched['status']);
        self::assertSame(3, $switched['version']);
        self::assertCount(1, $outboxEvents);
        self::assertSame('sites.release.changed', $outboxEvents[0]['eventType']);

        // Crash recovery after switch: replaying worker with same operationId is idempotent
        $replayed = $worker->handle([
            'companyId' => $this->companyId,
            'siteId' => $siteId,
            'releaseId' => $intent['releaseId'],
            'operationId' => $operationId,
            'expectedVersion' => 2,
            'mediaRefs' => $intent['mediaRefs'],
        ], null, null, $db);
        self::assertSame('succeeded', $replayed['status']);
        self::assertSame($intent['releaseId'], $replayed['releaseId']);

        // Operation status query
        $status = (new ReadSiteReleaseOperationQuery($repo))->execute($this->companyId, $siteId, $operationId, $db);
        self::assertSame('succeeded', $status['status']);
        self::assertSame($intent['releaseId'], $status['resultRef']);

        // Render public HTML for / and /about
        $homeResp = $controller(Request::create('http://'.$hostname.'/'), $trustedDomains, $switched['mediaGrants'], $db);
        self::assertSame(200, $homeResp->getStatusCode());
        $homeHtml = (string) $homeResp->getContent();
        self::assertStringContainsString('Welcome Live', $homeHtml);
        self::assertStringContainsString('/public-media/pub_opaque_copy_key_0000000001', $homeHtml);
        self::assertStringNotContainsString('/api/v1/files/', $homeHtml);

        $aboutResp = $controller(Request::create('http://'.$hostname.'/about'), $trustedDomains, $switched['mediaGrants'], $db);
        self::assertSame(200, $aboutResp->getStatusCode());
        self::assertStringContainsString('Company story', (string) $aboutResp->getContent());

        // Host / X-Forwarded-Host spoofing is rejected
        $spoofedReq = Request::create('http://'.$hostname.'/');
        $spoofedReq->headers->set('X-Forwarded-Host', 'evil.example.test');
        $spoofedResp = $controller($spoofedReq, $trustedDomains, $switched['mediaGrants'], $db);
        self::assertSame(403, $spoofedResp->getStatusCode());

        // Unknown host is 404
        $unknownResp = $controller(Request::create('http://unknown.example.test/'), $trustedDomains, [], $db);
        self::assertSame(404, $unknownResp->getStatusCode());
    }

    public function testConcurrentPublishAndRevokedMediaBlockNewRelease(): void
    {
        $db = self::$db;
        self::assertNotNull($db);

        $siteId = '01950000-0000-7000-8000-000000000902';
        $hostname = 'concurrent.example.test';
        $this->insertSite($siteId, $hostname);

        $trustedDomains = [
            $hostname => [
                'tenantBinding' => 'acc_test_binding',
                'companyId' => $this->companyId,
                'siteId' => $siteId,
                'domainClaimId' => $this->domainClaimId,
            ],
        ];

        $repo = new PublishSiteRepository($db);
        (new BindSiteDomainAction($repo))->execute($this->companyId, $siteId, $hostname, 'proof-2', 1, $trustedDomains, $db);

        $pageRepo = new SavePageRevisionRepository($db);
        $home = $pageRepo->createPage($this->companyId, $this->actorId, $siteId, 1, 'Home', [
            [
                'id' => 'img-1',
                'type' => 'image',
                'props' => ['media' => ['nodeId' => $this->nodeId, 'revisionId' => $this->mediaRevisionId]],
            ],
        ], null, $db);

        $input = PublishSiteInput::fromRaw($siteId, 2, [
            ['path' => '/', 'pageId' => $home['pageId'], 'revisionNo' => $home['revisionNo']],
        ], true);

        $op1 = '01950000-0000-7000-8000-000000000992';
        $op2 = '01950000-0000-7000-8000-000000000993';
        $intent1 = (new PublishSiteAction($repo))->execute($this->companyId, $this->actorId, $input, $op1, $db);
        $intent2 = (new PublishSiteAction($repo))->execute($this->companyId, $this->actorId, $input, $op2, $db);

        // Revoked media blocks release before CAS switch
        $revokedClient = new PublicReleaseMediaClient(static fn (): array => [
            'status' => 'revoked',
            'reasonCode' => 'media_grant_revoked',
        ]);
        $revokedWorker = new SiteReleaseWorker($repo, $revokedClient);
        try {
            $revokedWorker->handle([
                'companyId' => $this->companyId,
                'siteId' => $siteId,
                'releaseId' => $intent1['releaseId'],
                'operationId' => $op1,
                'expectedVersion' => 2,
                'mediaRefs' => $intent1['mediaRefs'],
            ], null, null, $db);
            self::fail('Expected sites.media_grant_revoked');
        } catch (DomainProblem $error) {
            self::assertSame(ProblemCategory::Conflict, $error->category);
            self::assertSame('sites.media_grant_revoked', $error->errorCode);
        }

        // First editor succeeds when media is granted
        $okClient = new PublicReleaseMediaClient(static fn (): array => [
            'status' => 'granted',
            'grantId' => 'grt_ok_001',
            'publicCopyKey' => 'pub_opaque_copy_key_0000000002',
            'digest' => str_repeat('b', 64),
        ]);
        $worker = new SiteReleaseWorker($repo, $okClient);
        $res1 = $worker->handle([
            'companyId' => $this->companyId,
            'siteId' => $siteId,
            'releaseId' => $intent1['releaseId'],
            'operationId' => $op1,
            'expectedVersion' => 2,
            'mediaRefs' => $intent1['mediaRefs'],
        ], null, null, $db);
        self::assertSame(3, $res1['version']);

        // Second concurrent editor with stale expectedVersion=2 gets 409 version_conflict
        try {
            $worker->handle([
                'companyId' => $this->companyId,
                'siteId' => $siteId,
                'releaseId' => $intent2['releaseId'],
                'operationId' => $op2,
                'expectedVersion' => 2,
                'mediaRefs' => $intent2['mediaRefs'],
            ], null, null, $db);
            self::fail('Expected sites.version_conflict');
        } catch (DomainProblem $error) {
            self::assertSame(ProblemCategory::Conflict, $error->category);
            self::assertSame('sites.version_conflict', $error->errorCode);
        }
    }

    public function testRejectsActiveFormBlocksAndEnforcesRlsIsolation(): void
    {
        $db = self::$db;
        self::assertNotNull($db);

        $siteId = '01950000-0000-7000-8000-000000000903';
        $this->insertSite($siteId, 'forms.example.test');
        $pageRepo = new SavePageRevisionRepository($db);
        $page = $pageRepo->createPage($this->companyId, $this->actorId, $siteId, 1, 'Contact', [
            ['id' => 'f-1', 'type' => 'form', 'props' => ['slug' => 'lead']],
        ], null, $db);

        $repo = new PublishSiteRepository($db);
        $input = PublishSiteInput::fromRaw($siteId, 1, [
            ['path' => '/', 'pageId' => $page['pageId'], 'revisionNo' => $page['revisionNo']],
        ], false);

        try {
            (new PreviewSiteReleaseAction($repo))->execute($this->companyId, $input, $db);
            self::fail('Expected sites.form_blocks_disabled');
        } catch (DomainProblem $error) {
            self::assertSame(ProblemCategory::Validation, $error->category);
            self::assertSame('sites.form_blocks_disabled', $error->errorCode);
        }

        // Switch runtime RLS scope to another company: must not see siteId
        $this->setRuntimeScope($this->otherCompanyId);
        $visible = $db->select('SELECT id FROM sites.sites WHERE id = ?::uuid', [$siteId]);
        self::assertSame([], $visible);
    }

    private function insertSite(string $siteId, string $hostname): void
    {
        self::assertNotNull(self::$db);
        self::$db->insert(
            'INSERT INTO sites.sites (company_id, id, hostname, owner_id) VALUES (?::uuid, ?::uuid, ?, ?::uuid)',
            [$this->companyId, $siteId, $hostname, $this->actorId],
        );
    }

    private function setRuntimeScope(string $companyId): void
    {
        self::assertNotNull(self::$db);
        self::$db->unprepared('RESET ROLE;');
        self::$db->unprepared(sprintf("SELECT set_config('flexcrm.account_id', '%s', false);", $this->accountId));
        self::$db->unprepared(sprintf("SELECT set_config('flexcrm.company_id', '%s', false);", $companyId));
        self::$db->unprepared(sprintf("SELECT set_config('flexcrm.active_company_id', '%s', false);", $companyId));
        self::$db->unprepared(sprintf("SELECT set_config('flexcrm.visible_company_ids', '{%s}', false);", $companyId));
        self::$db->unprepared('SET ROLE crm_core_runtime;');
    }
}
