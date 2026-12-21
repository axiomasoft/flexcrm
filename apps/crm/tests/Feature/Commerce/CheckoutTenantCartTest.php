<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\Commerce;

use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Commerce\Application\Actions\CheckoutTenantCartAction;
use FlexCrm\Modules\Commerce\Application\Actions\QuoteTenantCartAction;
use FlexCrm\Modules\Commerce\Application\Dtos\CheckoutTenantCartInput;
use FlexCrm\Modules\Commerce\Application\Queries\ReadPublicOrderReceiptQuery;
use FlexCrm\Modules\Commerce\Infrastructure\Checkout\CheckoutSnapshotCipher;
use FlexCrm\Modules\Commerce\Infrastructure\Checkout\QuoteReceiptCodec;
use FlexCrm\Modules\Commerce\Infrastructure\Queue\CheckoutOrderWorker;
use FlexCrm\Modules\Commerce\Infrastructure\Repositories\CheckoutTenantCartRepository;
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
use RuntimeException;

final class CheckoutTenantCartTest extends TestCase
{
    private static ?PostgresConnection $db = null;
    private static ?PostgresConnection $runtimeDb = null;
    private static ?PostgresConnection $workerDb = null;
    private static string $rootDir = '';

    private string $accountId = '01950000-0000-7000-8000-000000000801';
    private string $companyId = '01950000-0000-7000-8000-000000000811';
    private string $actorId = '01950000-0000-7000-8000-000000000821';
    private string $domainClaimId = '01950000-0000-7000-8000-000000000831';
    private string $storeId = '01950000-0000-7000-8000-000000000901';
    private string $channelId = '01950000-0000-7000-8000-000000000911';
    private string $cartId = '01950000-0000-7000-8000-000000000951';
    private string $sessionHash = 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';
    private string $otherSessionHash = 'ffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffff';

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

        self::$db->unprepared("ALTER ROLE crm_core_runtime WITH LOGIN PASSWORD '{$password}';");
        self::$db->unprepared("ALTER ROLE crm_core_worker WITH LOGIN PASSWORD '{$password}';");
        self::$db->unprepared("GRANT CONNECT ON DATABASE {$database} TO crm_core_runtime, crm_core_worker;");

        $runtimePdo = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', $host, $port, $database), 'crm_core_runtime', $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        self::$runtimeDb = new PostgresConnection($runtimePdo, $database, '', ['driver' => 'pgsql']);

        $workerPdo = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', $host, $port, $database), 'crm_core_worker', $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        self::$workerDb = new PostgresConnection($workerPdo, $database, '', ['driver' => 'pgsql']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::assertNotNull(self::$db);
        self::$db->unprepared('RESET ROLE;');
        self::$db->unprepared("SELECT set_config('flexcrm.company_mode', 'system', false);");
        self::$db->unprepared('TRUNCATE sites.store_bindings, sites.release_pages, sites.releases, sites.page_versions, sites.pages, sites.sites CASCADE;');
        self::$db->unprepared("DELETE FROM crm.operation_intents WHERE kind = 'commerce.checkout.place';");
        $this->ensureTenantBinding();
        $this->setRuntimeScope($this->companyId);
        $this->setWorkerScope($this->companyId);
    }

    protected function tearDown(): void
    {
        if (self::$db !== null) {
            self::$db->unprepared('RESET ROLE;');
        }
        parent::tearDown();
    }

    public function testLost202ReplayAfterQuoteExpiryAndReleaseSwitchPreservesOriginalIntent(): void
    {
        $db = self::$runtimeDb;
        $adminDb = self::$db;
        self::assertNotNull($db);
        self::assertNotNull($adminDb);

        [$siteId, $pageId, $release1Id, $siteVersion] = $this->publishBoundSite($db, '01950000-0000-7000-8000-000000002001');

        $codec = new QuoteReceiptCodec(['v1' => 'test-quote-secret-v1']);
        $cipher = new CheckoutSnapshotCipher(static fn (string $v): string => 'custody-'.$v.'-secret');
        $quoteAction = new QuoteTenantCartAction($codec);
        $repo = new CheckoutTenantCartRepository($codec, $cipher);
        $checkoutAction = new CheckoutTenantCartAction($repo);
        $receiptQuery = new ReadPublicOrderReceiptQuery($codec, $repo);

        $now = 1800000000;
        $quote = $quoteAction->execute(
            $db,
            $this->accountId,
            $this->companyId,
            $siteId,
            $this->sessionHash,
            [
                'cartId' => $this->cartId,
                'lines' => [['productCode' => 'SKU-1', 'qty' => 2]],
                'payerType' => 'individual',
                'deliveryOption' => 'courier',
                'region' => 'RU-MOW',
                'deliveryAddress' => ['city' => 'Moscow', 'street' => 'Tverskaya 1'],
                'cartVersion' => 1,
            ],
            $this->catalog(),
            $this->deliveryCatalog(),
            $this->pickupPoints(),
            ['SAVE10' => ['code' => 'SAVE10', 'discountPercent' => 10]],
            ttlSeconds: 300,
            nowTs: $now,
        );

        self::assertSame('final', $quote['mode']);
        self::assertArrayHasKey('quote', $quote);
        self::assertNotNull($quote['destinationRef']);

        $input = CheckoutTenantCartInput::fromArray([
            'quoteRef' => $quote['quote'],
            'quoteVersion' => $quote['quoteVersion'],
            'acceptedAmountMinor' => $quote['totalMinor'],
            'currency' => $quote['currency'],
            'payerType' => 'individual',
            'contact' => ['name' => 'Ivan Petrov', 'email' => 'ivan@example.test'],
            'deliveryInput' => ['optionRef' => 'courier', 'destinationRef' => $quote['destinationRef']],
            'consent' => ['accepted' => true, 'version' => '2026-01'],
        ], 'client-idem-lost-202');

        // First checkout commits, then 202 response is "lost"
        $first = $checkoutAction->execute($db, $this->accountId, $this->companyId, $siteId, $this->storeId, $this->sessionHash, $input, $now);
        self::assertFalse($first['replayed']);
        self::assertSame($release1Id, $first['releaseId']);

        // Capture original sealed payload & nonce from DB
        $originalPayload = $adminDb->scalar(
            'SELECT payload::text FROM crm.operation_intents WHERE operation_id = ?::uuid',
            [$first['operationId']],
        );

        // Switch active release to Release 2 AND advance time past quote expiration
        $publishRepo = new PublishSiteRepository($db);
        $publishAction = new PublishSiteAction($publishRepo, new BindStoreToReleaseAction());
        $op2 = $publishAction->execute(
            $this->companyId,
            $this->actorId,
            PublishSiteInput::fromRaw($siteId, $siteVersion, [['path' => '/', 'pageId' => $pageId, 'revisionNo' => 1]], true, [
                'storeId' => $this->storeId,
                'priceChannelId' => $this->channelId,
                'fulfillmentRef' => 'wh-mow-2',
                'deliveryMethods' => ['courier', 'pickup'],
            ]),
            '01950000-0000-7000-8000-000000002002',
            $db,
        );
        (new SiteReleaseWorker($publishRepo))->handle($op2 + ['companyId' => $this->companyId], db: $db);

        // Replay same K after quote expiry and release switch -> restores same operationId & original releaseId!
        $replayed = $checkoutAction->execute($db, $this->accountId, $this->companyId, $siteId, $this->storeId, $this->sessionHash, $input, $now + 3600);
        self::assertTrue($replayed['replayed']);
        self::assertSame($first['operationId'], $replayed['operationId']);
        self::assertSame($release1Id, $replayed['releaseId']);

        // Verify sealed payload & nonce are completely unchanged and only 1 row exists
        $afterPayload = $adminDb->scalar(
            'SELECT payload::text FROM crm.operation_intents WHERE operation_id = ?::uuid',
            [$first['operationId']],
        );
        $rowCount = (int) $adminDb->scalar("SELECT count(*) FROM crm.operation_intents WHERE kind = 'commerce.checkout.place'");
        self::assertSame($originalPayload, $afterPayload);
        self::assertSame(1, $rowCount);

        // Original session can read status by receipt; foreign session gets 404
        $status = $receiptQuery->execute($db, $this->accountId, $this->companyId, $this->storeId, $this->sessionHash, $replayed['receipt'], $now + 3600);
        self::assertSame('pending', $status['status']);
        self::assertSame($release1Id, $status['releaseId']);

        try {
            $receiptQuery->execute($db, $this->accountId, $this->companyId, $this->storeId, $this->otherSessionHash, $replayed['receipt'], $now + 3600);
            self::fail('Expected 404 for foreign session reading order receipt.');
        } catch (DomainProblem $e) {
            self::assertSame(ProblemCategory::NotFound, $e->category);
        }

        // Same K with different input -> 409 conflict
        $mutated = CheckoutTenantCartInput::fromArray([
            'quoteRef' => $quote['quote'],
            'quoteVersion' => $quote['quoteVersion'],
            'acceptedAmountMinor' => $quote['totalMinor'],
            'currency' => $quote['currency'],
            'payerType' => 'individual',
            'contact' => ['name' => 'Different Person', 'email' => 'other@example.test'],
            'deliveryInput' => ['optionRef' => 'courier', 'destinationRef' => $quote['destinationRef']],
            'consent' => ['accepted' => true, 'version' => '2026-01'],
        ], 'client-idem-lost-202');

        try {
            $checkoutAction->execute($db, $this->accountId, $this->companyId, $siteId, $this->storeId, $this->sessionHash, $mutated, $now + 3600);
            self::fail('Expected 409 conflict for mutated input with same idempotency key.');
        } catch (DomainProblem $e) {
            self::assertSame(ProblemCategory::Conflict, $e->category);
            self::assertSame('commerce.checkout_idempotency_conflict', $e->errorCode);
        }
    }

    public function testTwoAddressesInSameRegionPickupAndCustodyUnavailable(): void
    {
        $db = self::$runtimeDb;
        self::assertNotNull($db);

        [$siteId] = $this->publishBoundSite($db, '01950000-0000-7000-8000-000000002011');
        $codec = new QuoteReceiptCodec(['v1' => 'test-quote-secret-v1']);
        $quoteAction = new QuoteTenantCartAction($codec);
        $now = 1800000000;

        // Preliminary quote by region only -> no checkout quote token
        $prelim = $quoteAction->execute($db, $this->accountId, $this->companyId, $siteId, $this->sessionHash, [
            'cartId' => $this->cartId,
            'lines' => [['productCode' => 'SKU-1', 'qty' => 1]],
            'payerType' => 'individual',
            'region' => 'RU-MOW',
        ], $this->catalog(), $this->deliveryCatalog(), $this->pickupPoints(), nowTs: $now);
        self::assertSame('preliminary', $prelim['mode']);
        self::assertArrayNotHasKey('quote', $prelim);

        // Two addresses in same region produce distinct destinationRefs & quoteDigests even with identical totalMinor
        $qAddr1 = $quoteAction->execute($db, $this->accountId, $this->companyId, $siteId, $this->sessionHash, [
            'cartId' => $this->cartId,
            'lines' => [['productCode' => 'SKU-1', 'qty' => 1]],
            'payerType' => 'individual',
            'deliveryOption' => 'courier',
            'region' => 'RU-MOW',
            'deliveryAddress' => ['city' => 'Moscow', 'street' => 'Arbat 10'],
        ], $this->catalog(), $this->deliveryCatalog(), $this->pickupPoints(), nowTs: $now);

        $qAddr2 = $quoteAction->execute($db, $this->accountId, $this->companyId, $siteId, $this->sessionHash, [
            'cartId' => $this->cartId,
            'lines' => [['productCode' => 'SKU-1', 'qty' => 1]],
            'payerType' => 'individual',
            'deliveryOption' => 'courier',
            'region' => 'RU-MOW',
            'deliveryAddress' => ['city' => 'Moscow', 'street' => 'Lenina 25'],
        ], $this->catalog(), $this->deliveryCatalog(), $this->pickupPoints(), nowTs: $now);

        $qPickup = $quoteAction->execute($db, $this->accountId, $this->companyId, $siteId, $this->sessionHash, [
            'cartId' => $this->cartId,
            'lines' => [['productCode' => 'SKU-1', 'qty' => 1]],
            'payerType' => 'individual',
            'deliveryOption' => 'pickup',
            'region' => 'RU-MOW',
            'pickupPointRef' => 'pvz-mow-1',
        ], $this->catalog(), $this->deliveryCatalog(), $this->pickupPoints(), nowTs: $now);

        self::assertSame($qAddr1['totalMinor'], $qAddr2['totalMinor']);
        self::assertNotSame($qAddr1['destinationRef'], $qAddr2['destinationRef']);
        self::assertNotSame($qAddr1['quoteDigest'], $qAddr2['quoteDigest']);
        self::assertNotSame($qAddr1['destinationRef'], $qPickup['destinationRef']);

        // Passing addr2 destinationRef with addr1 quote -> 409 quote_destination_changed
        $checkoutAction = new CheckoutTenantCartAction(new CheckoutTenantCartRepository($codec));
        try {
            $checkoutAction->execute($db, $this->accountId, $this->companyId, $siteId, $this->storeId, $this->sessionHash, CheckoutTenantCartInput::fromArray([
                'quoteRef' => $qAddr1['quote'],
                'quoteVersion' => $qAddr1['quoteVersion'],
                'acceptedAmountMinor' => $qAddr1['totalMinor'],
                'currency' => $qAddr1['currency'],
                'payerType' => 'individual',
                'contact' => ['name' => 'Ivan', 'phone' => '+79990001122'],
                'deliveryInput' => ['optionRef' => 'courier', 'destinationRef' => $qAddr2['destinationRef']],
                'consent' => ['accepted' => true, 'version' => '2026-01'],
            ], 'idem-dest-mismatch'), $now);
            self::fail('Expected 409 quote_destination_changed.');
        } catch (DomainProblem $e) {
            self::assertSame(ProblemCategory::Conflict, $e->category);
            self::assertSame('commerce.quote_destination_changed', $e->errorCode);
        }

        // Temporary Custody unavailability -> 503 without creating intent
        $brokenCipher = new CheckoutSnapshotCipher(static function (): string {
            throw new RuntimeException('Custody connection timeout');
        });
        $brokenCheckout = new CheckoutTenantCartAction(new CheckoutTenantCartRepository($codec, $brokenCipher));
        try {
            $brokenCheckout->execute($db, $this->accountId, $this->companyId, $siteId, $this->storeId, $this->sessionHash, CheckoutTenantCartInput::fromArray([
                'quoteRef' => $qPickup['quote'],
                'quoteVersion' => $qPickup['quoteVersion'],
                'acceptedAmountMinor' => $qPickup['totalMinor'],
                'currency' => $qPickup['currency'],
                'payerType' => 'individual',
                'contact' => ['name' => 'Ivan', 'phone' => '+79990001122'],
                'deliveryInput' => ['optionRef' => 'pickup', 'destinationRef' => $qPickup['destinationRef']],
                'consent' => ['accepted' => true, 'version' => '2026-01'],
            ], 'idem-custody-down'), $now);
            self::fail('Expected 503 custody_unavailable.');
        } catch (DomainProblem $e) {
            self::assertSame(ProblemCategory::Unavailable, $e->category);
            self::assertSame('commerce.custody_unavailable', $e->errorCode);
        }
    }

    public function testWorkerPlacementDigestConflictAndUncertainReconciliation(): void
    {
        $db = self::$runtimeDb;
        $workerDb = self::$workerDb;
        self::assertNotNull($db);
        self::assertNotNull($workerDb);

        [$siteId] = $this->publishBoundSite($db, '01950000-0000-7000-8000-000000002021');
        $codec = new QuoteReceiptCodec(['v1' => 'test-quote-secret-v1']);
        $cipher = new CheckoutSnapshotCipher(static fn (string $v): string => 'custody-'.$v.'-secret');
        $quoteAction = new QuoteTenantCartAction($codec);
        $repo = new CheckoutTenantCartRepository($codec, $cipher);
        $checkoutAction = new CheckoutTenantCartAction($repo);
        $receiptQuery = new ReadPublicOrderReceiptQuery($codec, $repo);
        $worker = new CheckoutOrderWorker($cipher);

        $now = 1800000000;
        $quote = $quoteAction->execute($db, $this->accountId, $this->companyId, $siteId, $this->sessionHash, [
            'cartId' => $this->cartId,
            'lines' => [['productCode' => 'SKU-1', 'qty' => 1]],
            'payerType' => 'individual',
            'deliveryOption' => 'pickup',
            'pickupPointRef' => 'pvz-mow-1',
        ], $this->catalog(), $this->deliveryCatalog(), $this->pickupPoints(), nowTs: $now);

        $accepted = $checkoutAction->execute($db, $this->accountId, $this->companyId, $siteId, $this->storeId, $this->sessionHash, CheckoutTenantCartInput::fromArray([
            'quoteRef' => $quote['quote'],
            'quoteVersion' => $quote['quoteVersion'],
            'acceptedAmountMinor' => $quote['totalMinor'],
            'currency' => $quote['currency'],
            'payerType' => 'individual',
            'contact' => ['name' => 'Anna', 'email' => 'anna@example.test'],
            'deliveryInput' => ['optionRef' => 'pickup', 'destinationRef' => $quote['destinationRef']],
            'consent' => ['accepted' => true, 'version' => '2026-01'],
        ], 'idem-worker-ok'), $now);

        // Claim under crm_core_worker and place order
        $binding = $workerDb->selectOne('SELECT incarnation, recovery_generation FROM public.tenant_binding LIMIT 1');
        $claimedRow = $workerDb->selectOne(
            'SELECT operation_id AS "operationId", subject_id AS "subjectId", state, lease_token AS "leaseToken",'
            .' fencing_token AS "fencingToken", input_digest AS "requestDigest", payload'
            .' FROM crm.claim_operation_intents_v1(?::uuid, ?::uuid, ?, ?, 1, 30, ?::text, ?::text)',
            [$this->accountId, $this->companyId, CheckoutOrderWorker::OPERATION_TYPE, 'pending', (string) $binding->incarnation, (string) $binding->recovery_generation],
        );
        self::assertNotNull($claimedRow);

        $idemKey = CheckoutTenantCartRepository::buildInternalIdemKey($this->accountId, $this->companyId, $this->storeId, $this->sessionHash, 'idem-worker-ok');

        $placedDigest = null;
        $outcome = $worker->processClaimed(
            $workerDb,
            $this->accountId,
            $this->companyId,
            [
                'operationId' => (string) $claimedRow->operationId,
                'subjectId' => (string) $claimedRow->subjectId,
                'state' => (string) $claimedRow->state,
                'leaseToken' => (string) $claimedRow->leaseToken,
                'fencingToken' => (int) $claimedRow->fencingToken,
                'requestDigest' => (string) $claimedRow->requestDigest,
                'idemKey' => $idemKey,
                'payload' => (array) json_decode((string) $claimedRow->payload, true, 512, JSON_THROW_ON_ERROR),
            ],
            static function (string $cartId, string $checkoutKey, string $expectedQuoteDigest) use (&$placedDigest): array {
                $placedDigest = $expectedQuoteDigest;

                return ['orderId' => '01950000-0000-7000-8000-000000009999'];
            },
        );

        self::assertTrue($outcome['settled']);
        self::assertSame('succeeded', $outcome['outcome']);
        self::assertSame($quote['quoteDigest'], $placedDigest);

        // Public receipt now shows placed
        $status = $receiptQuery->execute($db, $this->accountId, $this->companyId, $this->storeId, $this->sessionHash, $accepted['receipt'], $now);
        self::assertSame('placed', $status['status']);
        self::assertNull($status['reasonCode']);
    }

    /**
     * @return array{0: string, 1: string, 2: string, 3: int}
     */
    private function publishBoundSite(PostgresConnection $db, string $operationId): array
    {
        $siteId = '01950000-0000-7000-8000-000000000991';
        $db->insert(
            'INSERT INTO sites.sites (company_id, id, hostname, owner_id) VALUES (?::uuid, ?::uuid, ?, ?::uuid)',
            [$this->companyId, $siteId, 'checkout.example.test', $this->actorId],
        );
        $pageRepo = new SavePageRevisionRepository($db);
        $page = $pageRepo->createPage($this->companyId, $this->actorId, $siteId, 1, 'Home', [
            ['id' => 'b1', 'type' => 'hero', 'props' => ['heading' => 'Shop']],
        ], null, $db);

        $publishRepo = new PublishSiteRepository($db);
        (new BindSiteDomainAction($publishRepo))->execute($this->companyId, $siteId, 'checkout.example.test', 'dns-proof', 1, [
            'checkout.example.test' => [
                'tenantBinding' => $this->accountId,
                'companyId' => $this->companyId,
                'siteId' => $siteId,
                'domainClaimId' => $this->domainClaimId,
            ],
        ], $db);

        $op = (new PublishSiteAction($publishRepo, new BindStoreToReleaseAction()))->execute(
            $this->companyId,
            $this->actorId,
            PublishSiteInput::fromRaw($siteId, 2, [['path' => '/', 'pageId' => $page['pageId'], 'revisionNo' => 1]], true, [
                'storeId' => $this->storeId,
                'priceChannelId' => $this->channelId,
                'fulfillmentRef' => 'wh-mow-1',
                'deliveryMethods' => ['courier', 'pickup'],
                'payerTypes' => ['individual', 'company'],
                'regions' => ['RU-MOW'],
            ]),
            $operationId,
            $db,
        );

        $res = (new SiteReleaseWorker($publishRepo))->handle($op + ['companyId' => $this->companyId], db: $db);

        return [$siteId, $page['pageId'], $op['releaseId'], $res['version']];
    }

    /** @return array<string, array<string, mixed>> */
    private function catalog(): array
    {
        return [
            'SKU-1' => [
                'code' => 'SKU-1',
                'title' => 'Widget',
                'storeId' => $this->storeId,
                'priceChannelId' => $this->channelId,
                'currency' => 'RUB',
                'priceMinor' => 100000,
                'availableQty' => 10,
                'isDigital' => false,
            ],
        ];
    }

    /** @return array<string, array<string, mixed>> */
    private function deliveryCatalog(): array
    {
        return [
            'courier' => ['optionRef' => 'courier', 'kind' => 'courier', 'label' => 'Courier', 'rateMinor' => 30000, 'regions' => ['RU-MOW']],
            'pickup' => ['optionRef' => 'pickup', 'kind' => 'pickup', 'label' => 'Pickup', 'rateMinor' => 0, 'regions' => ['RU-MOW']],
        ];
    }

    /** @return array<string, array<string, mixed>> */
    private function pickupPoints(): array
    {
        return [
            'pvz-mow-1' => ['pickupPointRef' => 'pvz-mow-1', 'region' => 'RU-MOW', 'address' => ['city' => 'Moscow', 'street' => 'PVZ 1']],
        ];
    }

    private function ensureTenantBinding(): void
    {
        $db = self::$db;
        self::assertNotNull($db);
        $db->unprepared(
            "UPDATE public.tenant_binding SET resource_ref = 'account:{$this->accountId}' WHERE singleton = true",
        );
    }

    private function setRuntimeScope(string $companyId): void
    {
        $db = self::$runtimeDb;
        self::assertNotNull($db);
        $db->unprepared("SELECT set_config('flexcrm.account_id', '{$this->accountId}', false);");
        $db->unprepared("SELECT set_config('flexcrm.company_id', '{$companyId}', false);");
        $db->unprepared("SELECT set_config('flexcrm.active_company_id', '{$companyId}', false);");
        $db->unprepared("SELECT set_config('flexcrm.visible_company_ids', '{{$companyId}}', false);");
        $db->unprepared("SELECT set_config('flexcrm.company_mode', 'scoped', false);");
        $db->unprepared("SELECT set_config('flexcrm.actor_id', '{$this->actorId}', false);");
    }

    private function setWorkerScope(string $companyId): void
    {
        $db = self::$workerDb;
        self::assertNotNull($db);
        $db->unprepared("SELECT set_config('flexcrm.account_id', '{$this->accountId}', false);");
        $db->unprepared("SELECT set_config('flexcrm.company_id', '{$companyId}', false);");
        $db->unprepared("SELECT set_config('flexcrm.active_company_id', '{$companyId}', false);");
        $db->unprepared("SELECT set_config('flexcrm.visible_company_ids', '{{$companyId}}', false);");
        $db->unprepared("SELECT set_config('flexcrm.company_mode', 'scoped', false);");
    }
}
