<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\Sites;

use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Commerce\Application\Queries\ReadPublicStoreCatalogQuery;
use FlexCrm\Modules\Commerce\Application\Queries\ReadPublicStoreProductQuery;
use FlexCrm\Modules\Sites\Application\Actions\ActivateSiteReleaseAction;
use FlexCrm\Modules\Sites\Application\Actions\BindSiteDomainAction;
use FlexCrm\Modules\Sites\Application\Actions\BindStoreToReleaseAction;
use FlexCrm\Modules\Sites\Application\Actions\PublishSiteAction;
use FlexCrm\Modules\Sites\Application\Dtos\PublishSiteInput;
use FlexCrm\Modules\Sites\Infrastructure\Queue\SiteReleaseWorker;
use FlexCrm\Modules\Sites\Infrastructure\Repositories\PublishSiteRepository;
use FlexCrm\Modules\Sites\Infrastructure\Repositories\SavePageRevisionRepository;
use Illuminate\Database\PostgresConnection;
use PDO;
use PHPUnit\Framework\TestCase;

final class BindStoreToReleaseTest extends TestCase
{
    private static ?PostgresConnection $db = null;
    private static string $rootDir = '';

    private string $accountId = '01950000-0000-7000-8000-000000000801';
    private string $companyId = '01950000-0000-7000-8000-000000000811';
    private string $otherCompanyId = '01950000-0000-7000-8000-000000000812';
    private string $actorId = '01950000-0000-7000-8000-000000000821';
    private string $domainClaim1 = '01950000-0000-7000-8000-000000000831';
    private string $domainClaim2 = '01950000-0000-7000-8000-000000000832';
    private string $storeA = '01950000-0000-7000-8000-000000000901';
    private string $storeB = '01950000-0000-7000-8000-000000000902';
    private string $channelA = '01950000-0000-7000-8000-000000000911';
    private string $channelB = '01950000-0000-7000-8000-000000000912';

    public static function setUpBeforeClass(): void
    {
        if (is_file('/opt/flexcrm/apps/crm/vendor/autoload.php')) {
            require_once '/opt/flexcrm/apps/crm/vendor/autoload.php';
        }
        self::$rootDir = dirname(__DIR__, 5);
        spl_autoload_register(static function (string $class): void {
            foreach ([
                'FlexCrm\\Modules\\Sites\\' => self::$rootDir.'/modules/crm/Sites/src/',
                'FlexCrm\\Modules\\Commerce\\' => self::$rootDir.'/modules/crm/Commerce/src/',
            ] as $prefix => $baseDir) {
                if (str_starts_with($class, $prefix)) {
                    $file = $baseDir.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
                    if (is_file($file)) {
                        require_once $file;
                    }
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

        if (self::$db->scalar("SELECT to_regclass('sites.sites')") === null) {
            $m1 = require self::$rootDir.'/apps/crm/database/migrations/2026_12_18_001081_expand_sites.php';
            (new \ReflectionMethod($m1, 'upTenant'))->invoke($m1, self::$db, new RlsPolicyBuilder(self::$db, 'crm'));
        }
        if (self::$db->scalar("SELECT to_regclass('sites.releases')") === null) {
            $m2 = require self::$rootDir.'/apps/crm/database/migrations/2026_12_18_001082_expand_releases.php';
            (new \ReflectionMethod($m2, 'upTenant'))->invoke($m2, self::$db, new RlsPolicyBuilder(self::$db, 'crm'));
        }
        if (self::$db->scalar("SELECT to_regclass('sites.store_bindings')") === null) {
            $m4 = require self::$rootDir.'/apps/crm/database/migrations/2026_12_18_001084_expand_store_bindings.php';
            (new \ReflectionMethod($m4, 'upTenant'))->invoke($m4, self::$db, new RlsPolicyBuilder(self::$db, 'crm'));
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::assertNotNull(self::$db);
        self::$db->unprepared('RESET ROLE;');
        self::$db->unprepared("SELECT set_config('flexcrm.company_mode', 'system', false);");
        self::$db->unprepared('TRUNCATE sites.store_bindings, sites.release_pages, sites.releases, sites.page_versions, sites.pages, sites.sites CASCADE;');
        $this->setRuntimeScope($this->companyId);
    }

    protected function tearDown(): void
    {
        if (self::$db !== null) {
            self::$db->unprepared('RESET ROLE;');
        }
        parent::tearDown();
    }

    public function testBindStoreToReleaseIsImmutableAndRestoredOnRollback(): void
    {
        $db = self::$db;
        self::assertNotNull($db);

        [$siteId, $pageId] = $this->createSiteWithHomePage($db, 'shop-a.example.test', $this->domainClaim1);
        $publishRepo = new PublishSiteRepository($db);
        $bindAction = new BindStoreToReleaseAction();
        $publishAction = new PublishSiteAction($publishRepo, $bindAction);
        $worker = new SiteReleaseWorker($publishRepo);

        // Release 1 with Store A / Channel A
        $op1 = $publishAction->execute(
            $this->companyId,
            $this->actorId,
            PublishSiteInput::fromRaw(
                $siteId,
                2,
                [['path' => '/', 'pageId' => $pageId, 'revisionNo' => 1]],
                true,
                [
                    'storeId' => $this->storeA,
                    'priceChannelId' => $this->channelA,
                    'fulfillmentRef' => 'wh-mow-1',
                    'deliveryMethods' => ['courier', 'pickup'],
                    'payerTypes' => ['individual'],
                    'regions' => ['RU-MOW'],
                    'paymentRestrictions' => ['testPaymentEnabled' => true],
                ],
            ),
            '01950000-0000-7000-8000-000000001001',
            $db,
        );
        self::assertArrayHasKey('storeBinding', $op1);
        self::assertSame($this->storeA, $op1['storeBinding']['storeId']);

        $res1 = $worker->handle($op1 + ['companyId' => $this->companyId], db: $db);
        self::assertSame($this->storeA, $res1['storeBinding']['storeId']);

        // Active release is strictly read-only
        try {
            $bindAction->execute($db, $this->companyId, $siteId, $op1['releaseId'], [
                'storeId' => $this->storeB,
                'priceChannelId' => $this->channelB,
                'fulfillmentRef' => 'wh-spb-1',
            ]);
            self::fail('Expected active release to reject store binding modification.');
        } catch (DomainProblem $e) {
            self::assertSame(ProblemCategory::Conflict, $e->category);
            self::assertSame('sites.active_release_readonly', $e->errorCode);
        }

        // Release 2 with Store B / Channel B
        $op2 = $publishAction->execute(
            $this->companyId,
            $this->actorId,
            PublishSiteInput::fromRaw(
                $siteId,
                $res1['version'],
                [['path' => '/', 'pageId' => $pageId, 'revisionNo' => 1]],
                true,
                [
                    'storeId' => $this->storeB,
                    'priceChannelId' => $this->channelB,
                    'fulfillmentRef' => 'wh-spb-1',
                    'deliveryMethods' => ['pickup'],
                ],
            ),
            '01950000-0000-7000-8000-000000001002',
            $db,
        );

        $res2 = $worker->handle($op2 + ['companyId' => $this->companyId], db: $db);

        $active2 = $bindAction->findForActiveRelease($db, $this->companyId, $siteId);
        self::assertNotNull($active2);
        self::assertSame($this->storeB, $active2['storeId']);

        // Rollback to Release 1 restores Store A binding
        $activate = new ActivateSiteReleaseAction($publishRepo);
        $activate->execute($this->companyId, $siteId, $op1['releaseId'], $res2['version'], 'Rollback to store A', db: $db);

        $restored = $bindAction->findForActiveRelease($db, $this->companyId, $siteId);
        self::assertNotNull($restored);
        self::assertSame($this->storeA, $restored['storeId']);
        self::assertSame($this->channelA, $restored['priceChannelId']);
        self::assertSame('wh-mow-1', $restored['fulfillmentRef']);

        // RLS isolation: other company cannot read store_bindings
        $this->setRuntimeScope($this->otherCompanyId);
        self::assertNull($bindAction->findForActiveRelease($db, $this->companyId, $siteId));
    }

    public function testTwoStorefrontsIsolatePricesAndOutOfStockVisibility(): void
    {
        $db = self::$db;
        self::assertNotNull($db);

        [$siteA, $pageA] = $this->createSiteWithHomePage($db, 'retail.example.test', $this->domainClaim1);
        [$siteB, $pageB] = $this->createSiteWithHomePage($db, 'wholesale.example.test', $this->domainClaim2);

        $publishRepo = new PublishSiteRepository($db);
        $publishAction = new PublishSiteAction($publishRepo, new BindStoreToReleaseAction());
        $worker = new SiteReleaseWorker($publishRepo);

        $opA = $publishAction->execute(
            $this->companyId,
            $this->actorId,
            PublishSiteInput::fromRaw($siteA, 2, [['path' => '/', 'pageId' => $pageA, 'revisionNo' => 1]], true, [
                'storeId' => $this->storeA,
                'priceChannelId' => $this->channelA,
                'fulfillmentRef' => 'wh-1',
                'showOutOfStock' => true,
            ]),
            '01950000-0000-7000-8000-000000001011',
            $db,
        );
        $opB = $publishAction->execute(
            $this->companyId,
            $this->actorId,
            PublishSiteInput::fromRaw($siteB, 2, [['path' => '/', 'pageId' => $pageB, 'revisionNo' => 1]], true, [
                'storeId' => $this->storeB,
                'priceChannelId' => $this->channelB,
                'fulfillmentRef' => 'wh-2',
                'showOutOfStock' => false,
            ]),
            '01950000-0000-7000-8000-000000001012',
            $db,
        );

        $worker->handle($opA + ['companyId' => $this->companyId], db: $db);
        $worker->handle($opB + ['companyId' => $this->companyId], db: $db);

        $snapshot = [
            ['id' => 'p1', 'code' => 'SKU-1', 'title' => 'Widget', 'category' => 'Hardware', 'storeId' => $this->storeA, 'priceChannelId' => $this->channelA, 'currency' => 'RUB', 'priceMinor' => 150000, 'availableQty' => 5],
            ['id' => 'p2', 'code' => 'SKU-OOS', 'title' => 'Sold Out', 'category' => 'Hardware', 'storeId' => $this->storeA, 'priceChannelId' => $this->channelA, 'currency' => 'RUB', 'priceMinor' => 50000, 'availableQty' => 0],
            ['id' => 'p3', 'code' => 'SKU-1', 'title' => 'Widget', 'category' => 'Hardware', 'storeId' => $this->storeB, 'priceChannelId' => $this->channelB, 'currency' => 'RUB', 'priceMinor' => 120000, 'availableQty' => 50],
            ['id' => 'p4', 'code' => 'SKU-OOS', 'title' => 'Sold Out', 'category' => 'Hardware', 'storeId' => $this->storeB, 'priceChannelId' => $this->channelB, 'currency' => 'RUB', 'priceMinor' => 40000, 'availableQty' => 0],
        ];

        $catalogQuery = new ReadPublicStoreCatalogQuery();
        $productQuery = new ReadPublicStoreProductQuery();

        $catA = $catalogQuery->execute($db, $this->companyId, $siteA, $snapshot);
        $catB = $catalogQuery->execute($db, $this->companyId, $siteB, $snapshot);

        self::assertCount(2, $catA['items']);
        self::assertCount(1, $catB['items']); // showOutOfStock=false hides SKU-OOS

        $prodA = $productQuery->execute($db, $this->companyId, $siteA, 'SKU-1', $snapshot);
        $prodB = $productQuery->execute($db, $this->companyId, $siteB, 'SKU-1', $snapshot);

        self::assertSame(150000, $prodA['priceMinor']);
        self::assertSame(120000, $prodB['priceMinor']);

        // Out-of-stock product hidden on Site B returns 404
        try {
            $productQuery->execute($db, $this->companyId, $siteB, 'SKU-OOS', $snapshot);
            self::fail('Expected 404 for hidden out-of-stock product.');
        } catch (DomainProblem $e) {
            self::assertSame(ProblemCategory::NotFound, $e->category);
        }
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function createSiteWithHomePage(PostgresConnection $db, string $hostname, string $domainClaimId): array
    {
        $siteId = '01950000-0000-7000-8000-'.substr(md5($hostname), 0, 12);
        $db->insert(
            'INSERT INTO sites.sites (company_id, id, hostname, owner_id) VALUES (?::uuid, ?::uuid, ?, ?::uuid)',
            [$this->companyId, $siteId, $hostname, $this->actorId],
        );
        $pageRepo = new SavePageRevisionRepository($db);
        $page = $pageRepo->createPage($this->companyId, $this->actorId, $siteId, 1, 'Home', [
            ['id' => 'b1', 'type' => 'hero', 'props' => ['heading' => 'Storefront']],
        ], null, $db);

        $bindDomain = new BindSiteDomainAction(new PublishSiteRepository($db));
        $bindDomain->execute($this->companyId, $siteId, $hostname, 'dns-proof-1', 1, [
            $hostname => [
                'tenantBinding' => $this->accountId,
                'companyId' => $this->companyId,
                'siteId' => $siteId,
                'domainClaimId' => $domainClaimId,
            ],
        ], $db);

        return [$siteId, $page['pageId']];
    }

    private function setRuntimeScope(string $companyId): void
    {
        $db = self::$db;
        self::assertNotNull($db);
        $db->unprepared('RESET ROLE;');
        $db->unprepared("SELECT set_config('flexcrm.account_id', '{$this->accountId}', false);");
        $db->unprepared("SELECT set_config('flexcrm.company_id', '{$companyId}', false);");
        $db->unprepared("SELECT set_config('flexcrm.active_company_id', '{$companyId}', false);");
        $db->unprepared("SELECT set_config('flexcrm.visible_company_ids', '{{$companyId}}', false);");
        $db->unprepared("SELECT set_config('flexcrm.company_mode', 'scoped', false);");
        $db->unprepared("SELECT set_config('flexcrm.actor_id', '{$this->actorId}', false);");
        $db->unprepared('SET ROLE crm_core_runtime;');
    }

    private function setWorkerScope(string $companyId): void
    {
        $db = self::$db;
        self::assertNotNull($db);
        $db->unprepared('RESET ROLE;');
        $db->unprepared("SELECT set_config('flexcrm.account_id', '{$this->accountId}', false);");
        $db->unprepared("SELECT set_config('flexcrm.company_id', '{$companyId}', false);");
        $db->unprepared("SELECT set_config('flexcrm.active_company_id', '{$companyId}', false);");
        $db->unprepared("SELECT set_config('flexcrm.visible_company_ids', '{{$companyId}}', false);");
        $db->unprepared("SELECT set_config('flexcrm.company_mode', 'scoped', false);");
        $db->unprepared('SET ROLE crm_core_worker;');
    }
}
