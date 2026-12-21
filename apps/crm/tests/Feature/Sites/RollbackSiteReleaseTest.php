<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\Sites;

use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Sites\Application\Actions\ActivateSiteReleaseAction;
use FlexCrm\Modules\Sites\Application\Actions\BindSiteDomainAction;
use FlexCrm\Modules\Sites\Application\Actions\PublishSiteAction;
use FlexCrm\Modules\Sites\Application\Dtos\PublishSiteInput;
use FlexCrm\Modules\Sites\Application\Dtos\SavePageRevisionInput;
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

final class RollbackSiteReleaseTest extends TestCase
{
    private static ?PostgresConnection $db = null;
    private static string $rootDir = '';

    private string $accountId = '01950000-0000-7000-8000-000000000801';
    private string $companyId = '01950000-0000-7000-8000-000000000811';
    private string $actorId = '01950000-0000-7000-8000-000000000821';
    private string $domainClaimId = '01950000-0000-7000-8000-000000000832';
    private string $nodeId = '01950000-0000-7000-8000-000000000842';
    private string $mediaRevisionId = '01950000-0000-7000-8000-000000000852';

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
        self::$db->unprepared(sprintf("SELECT set_config('flexcrm.account_id', '%s', false);", $this->accountId));
        self::$db->unprepared(sprintf("SELECT set_config('flexcrm.company_id', '%s', false);", $this->companyId));
        self::$db->unprepared(sprintf("SELECT set_config('flexcrm.active_company_id', '%s', false);", $this->companyId));
        self::$db->unprepared(sprintf("SELECT set_config('flexcrm.visible_company_ids', '{%s}', false);", $this->companyId));
        self::$db->unprepared('SET ROLE crm_core_runtime;');
    }

    protected function tearDown(): void
    {
        if (self::$db !== null) {
            self::$db->unprepared('RESET ROLE;');
        }
        parent::tearDown();
    }

    public function testRollbackToPreviousReadyReleaseAndInvalidateOldCache(): void
    {
        $db = self::$db;
        self::assertNotNull($db);

        $siteId = '01950000-0000-7000-8000-000000000911';
        $hostname = 'rollback.example.test';
        $db->insert(
            'INSERT INTO sites.sites (company_id, id, hostname, owner_id) VALUES (?::uuid, ?::uuid, ?, ?::uuid)',
            [$this->companyId, $siteId, $hostname, $this->actorId],
        );

        $trustedDomains = [
            $hostname => [
                'tenantBinding' => 'acc_test_binding',
                'companyId' => $this->companyId,
                'siteId' => $siteId,
                'domainClaimId' => $this->domainClaimId,
            ],
        ];

        $repo = new PublishSiteRepository($db);
        (new BindSiteDomainAction($repo))->execute($this->companyId, $siteId, $hostname, 'proof-rb', 1, $trustedDomains, $db);

        $pageRepo = new SavePageRevisionRepository($db);
        $rev1 = $pageRepo->createPage($this->companyId, $this->actorId, $siteId, 1, 'V1 Home', [
            [
                'id' => 'h-1',
                'type' => 'hero',
                'props' => [
                    'heading' => 'Release One',
                    'media' => ['nodeId' => $this->nodeId, 'revisionId' => $this->mediaRevisionId],
                ],
            ],
        ], null, $db);

        $rev2 = $pageRepo->save(
            $this->companyId,
            $this->actorId,
            new SavePageRevisionInput($siteId, $rev1['pageId'], 1, 1, 'V2 Home', [
                ['id' => 'h-1', 'type' => 'hero', 'props' => ['heading' => 'Release Two']],
            ]),
            null,
            $db,
        );

        $mediaGranted = true;
        $mediaClient = new PublicReleaseMediaClient(static function () use (&$mediaGranted): array {
            if (!$mediaGranted) {
                return ['status' => 'revoked', 'reasonCode' => 'media_grant_revoked'];
            }

            return [
                'status' => 'granted',
                'grantId' => 'grt_rb_001',
                'publicCopyKey' => 'pub_opaque_copy_key_rb00000001',
                'digest' => str_repeat('c', 64),
            ];
        });

        $publishAction = new PublishSiteAction($repo);
        $worker = new SiteReleaseWorker($repo, $mediaClient);

        // Publish release 1 (version 2 -> 3)
        $op1 = '01950000-0000-7000-8000-000000000995';
        $intent1 = $publishAction->execute($this->companyId, $this->actorId, PublishSiteInput::fromRaw($siteId, 2, [
            ['path' => '/', 'pageId' => $rev1['pageId'], 'revisionNo' => $rev1['revisionNo']],
        ], true), $op1, $db);
        $r1 = $worker->handle([
            'companyId' => $this->companyId,
            'siteId' => $siteId,
            'releaseId' => $intent1['releaseId'],
            'operationId' => $op1,
            'expectedVersion' => 2,
            'mediaRefs' => $intent1['mediaRefs'],
        ], null, null, $db);
        self::assertSame(3, $r1['version']);

        // Publish release 2 (version 3 -> 4)
        $op2 = '01950000-0000-7000-8000-000000000996';
        $intent2 = $publishAction->execute($this->companyId, $this->actorId, PublishSiteInput::fromRaw($siteId, 3, [
            ['path' => '/', 'pageId' => $rev1['pageId'], 'revisionNo' => $rev2['revisionNo']],
        ], true), $op2, $db);
        $r2 = $worker->handle([
            'companyId' => $this->companyId,
            'siteId' => $siteId,
            'releaseId' => $intent2['releaseId'],
            'operationId' => $op2,
            'expectedVersion' => 3,
            'mediaRefs' => $intent2['mediaRefs'],
        ], null, null, $db);
        self::assertSame(4, $r2['version']);

        // If release 1 media is revoked, rollback must fail closed
        $mediaGranted = false;
        $activateAction = new ActivateSiteReleaseAction($repo, $mediaClient);
        try {
            $activateAction->execute($this->companyId, $siteId, $intent1['releaseId'], 4, 'revert broken v2', null, null, $db);
            self::fail('Expected sites.media_grant_revoked');
        } catch (DomainProblem $error) {
            self::assertSame(ProblemCategory::Conflict, $error->category);
            self::assertSame('sites.media_grant_revoked', $error->errorCode);
        }

        // Restore media grant and roll back to release 1 (version 4 -> 5)
        $mediaGranted = true;
        $purged = [];
        $rolledBack = $activateAction->execute(
            $this->companyId,
            $siteId,
            $intent1['releaseId'],
            4,
            'revert broken v2',
            null,
            static function (string $sId, string $oldReleaseId) use (&$purged): void {
                $purged[] = [$sId, $oldReleaseId];
            },
            $db,
        );

        self::assertSame(5, $rolledBack['version']);
        self::assertSame($intent1['releaseId'], $rolledBack['releaseId']);
        self::assertSame($intent2['releaseId'], $rolledBack['previousReleaseId']);
        self::assertSame([[$siteId, $intent2['releaseId']]], $purged);

        // Public HTML now serves Release One
        $controller = new RenderPublicSitePageController(new ResolvePublicSiteQuery($repo));
        $resp = $controller(Request::create('http://'.$hostname.'/'), $trustedDomains, $r1['mediaGrants'], $db);
        self::assertSame(200, $resp->getStatusCode());
        self::assertStringContainsString('Release One', (string) $resp->getContent());

        // Stale expectedVersion on rollback returns 409 version_conflict
        try {
            $activateAction->execute($this->companyId, $siteId, $intent2['releaseId'], 4, 'stale retry', null, null, $db);
            self::fail('Expected sites.version_conflict');
        } catch (DomainProblem $error) {
            self::assertSame(ProblemCategory::Conflict, $error->category);
            self::assertSame('sites.version_conflict', $error->errorCode);
        }
    }
}
