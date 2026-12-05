<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Tests\Unit;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Commerce\Domain\Contracts\CommerzCatalogGateway;
use FlexCrm\Modules\Commerce\Domain\Contracts\CommerzOrderBillingGateway;
use FlexCrm\Modules\Commerce\Domain\Contracts\CommerzPricingGateway;
use FlexCrm\Modules\Commerce\Domain\Contracts\CommerzStockGateway;
use FlexCrm\Modules\Commerce\Domain\Contracts\CommerzSubscriptionGateway;
use FlexCrm\Modules\Commerce\Infrastructure\Commerz\CommerzCatalogAdapter;
use FlexCrm\Modules\Commerce\Infrastructure\Commerz\CommerzOrderBillingAdapter;
use FlexCrm\Modules\Commerce\Infrastructure\Commerz\CommerzPricingAdapter;
use FlexCrm\Modules\Commerce\Infrastructure\Commerz\CommerzStockAdapter;
use FlexCrm\Modules\Commerce\Infrastructure\Commerz\CommerzSubscriptionAdapter;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

$root = dirname(__DIR__, 5);
require_once $root.'/packages/testing/tests/bootstrap.php';
foreach ([
    '/modules/crm/Commerce/src/Domain/Problems/CommerceProblems.php',
    '/modules/crm/Commerce/src/Domain/Contracts/CommerzCatalogGateway.php',
    '/modules/crm/Commerce/src/Domain/Contracts/CommerzPricingGateway.php',
    '/modules/crm/Commerce/src/Domain/Contracts/CommerzStockGateway.php',
    '/modules/crm/Commerce/src/Domain/Contracts/CommerzOrderBillingGateway.php',
    '/modules/crm/Commerce/src/Domain/Contracts/CommerzSubscriptionGateway.php',
    '/modules/crm/Commerce/src/Infrastructure/Commerz/CommerzCatalogAdapter.php',
    '/modules/crm/Commerce/src/Infrastructure/Commerz/CommerzPricingAdapter.php',
    '/modules/crm/Commerce/src/Infrastructure/Commerz/CommerzStockAdapter.php',
    '/modules/crm/Commerce/src/Infrastructure/Commerz/CommerzOrderBillingAdapter.php',
    '/modules/crm/Commerce/src/Infrastructure/Commerz/CommerzSubscriptionAdapter.php',
] as $file) {
    require_once $root.$file;
}

final class CommerzAclBoundaryTest extends TestCase
{
    public function testZeroCommerzPackageImportsInDomainApplicationSalesAndVerticals(): void
    {
        $root = dirname(__DIR__, 5);
        $protectedDirs = [
            $root.'/modules/crm/Commerce/src/Domain',
            $root.'/modules/crm/Commerce/src/Application',
            $root.'/modules/crm/Commerce/src/Infrastructure/Persistence',
            $root.'/modules/crm/Commerce/src/Infrastructure/Files',
            $root.'/modules/crm/Commerce/src/Infrastructure/Outbox',
            $root.'/modules/crm/Commerce/src/Presentation',
            $root.'/modules/crm/Sales/src',
            $root.'/modules/verticals',
        ];

        $violations = [];
        foreach ($protectedDirs as $dir) {
            if (! is_dir($dir)) {
                continue;
            }
            $iter = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir));
            /** @var SplFileInfo $file */
            foreach ($iter as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                $contents = (string) file_get_contents($file->getPathname());
                if (preg_match('/^\s*use\s+(?:Axiomasoft\\\\)?Commerz\\\\/m', $contents) === 1
                    || preg_match('/\\\\(?:Axiomasoft\\\\)?Commerz\\\\/', $contents) === 1) {
                    $violations[] = $file->getPathname();
                }
            }
        }

        self::assertSame([], $violations, 'Axiomasoft\\Commerz\\* leaked outside Commerce/Infrastructure/Commerz/.');
    }

    public function testZeroFloatArithmeticInCommerceDomainAndApplication(): void
    {
        $root = dirname(__DIR__, 5);
        foreach ([
            $root.'/modules/crm/Commerce/src/Domain',
            $root.'/modules/crm/Commerce/src/Application',
        ] as $dir) {
            $iter = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir));
            /** @var SplFileInfo $file */
            foreach ($iter as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                $contents = (string) file_get_contents($file->getPathname());
                self::assertSame(
                    0,
                    preg_match('/\((?:float|double)\)|\bfloatval\s*\(|\bfloat\s+\$/', $contents),
                    'Float arithmetic detected in '.$file->getPathname(),
                );
            }
        }
    }

    public function testDeptracConfigIsolatesAxiomasoftCommerzToInfrastructureCommerz(): void
    {
        $root = dirname(__DIR__, 5);
        $deptracPath = $root.'/tools/deptrac/modules.yaml';
        self::assertFileExists($deptracPath);

        $yaml = (string) file_get_contents($deptracPath);
        self::assertStringContainsString('Commerce_Infrastructure_Commerz', $yaml);
        self::assertStringContainsString('Axiomasoft_Commerz', $yaml);
        self::assertStringContainsString('Commerce_Domain: [Commerce_Contracts, Platform_And_Sdk]', $yaml);
        self::assertStringContainsString('Commerce_Application: [Commerce_Domain, Commerce_Contracts, Commerce_Infrastructure_Other, Platform_And_Sdk]', $yaml);
        self::assertStringContainsString('skip_violations: {}', $yaml);
    }

    public function testFiveAclAdaptersImplementFiveGatewaysAndWrapInternalExceptionsIntoDomainProblem(): void
    {
        $catalog = new CommerzCatalogAdapter(null, new class {
            public function searchProducts(): array { throw new RuntimeException('Commerz not found error', 404); }
        });
        $pricing = new CommerzPricingAdapter(null, new class {
            public function resolvePrice(): array { throw new RuntimeException('Commerz validation failure', 422); }
        });
        $stock = new CommerzStockAdapter(null, new class {
            public function checkAvailability(): array { throw new RuntimeException('Commerz stock conflict', 409); }
        });
        $orders = new CommerzOrderBillingAdapter(new class {
            public function createAndPlaceOrder(): array { throw new RuntimeException('Commerz internal crash'); }
        });
        $subs = new CommerzSubscriptionAdapter(new class {
            public function updateSubscription(): array { throw new RuntimeException('Commerz permission denied', 403); }
        });

        self::assertInstanceOf(CommerzCatalogGateway::class, $catalog);
        self::assertInstanceOf(CommerzPricingGateway::class, $pricing);
        self::assertInstanceOf(CommerzStockGateway::class, $stock);
        self::assertInstanceOf(CommerzOrderBillingGateway::class, $orders);
        self::assertInstanceOf(CommerzSubscriptionGateway::class, $subs);

        $calls = [
            static fn () => $catalog->searchProducts('c1', 'server'),
            static fn () => $pricing->resolvePrice('c1', 'v1', '1.000000'),
            static fn () => $stock->checkAvailability('c1', 'v1'),
            static fn () => $orders->createAndPlaceOrder('c1', 'q1', [], 'RUB', '2026-01-15'),
            static fn () => $subs->updateSubscription('c1', 's1', 'pause'),
        ];

        foreach ($calls as $call) {
            try {
                $call();
                self::fail('Expected DomainProblem wrapping Commerz internal failure.');
            } catch (DomainProblem $problem) {
                self::assertStringStartsWith('commerce.', $problem->errorCode);
                self::assertNull($problem->getPrevious(), 'Internal Commerz exception must not leak via getPrevious().');
            }
        }
    }

    public function testCatalogPriceSqlIsScopedToTheCompanyChannelLikeResolvePrice(): void
    {
        $companyId = '018f5b3a-6c2d-7a11-8e4f-9a0b1c2d3e4f';
        $variantId = '018f5b3a-6c2d-7a11-8e4f-9a0b1c2d3e50';
        $row = (object) [
            'product_id' => '018f5b3a-6c2d-7a11-8e4f-9a0b1c2d3e51',
            'variant_id' => $variantId,
            'sku' => 'BOLT-1',
            'title' => 'Bolt',
            'currency' => 'RUB',
            'unit_minor' => 1500,
            'status' => 'active',
        ];
        $captured = [];
        $connection = $this->createMock(ConnectionInterface::class);
        $connection->method('select')->willReturnCallback(
            static function (string $query, array $bindings = [], bool $useReadPdo = true) use (&$captured, $row): array {
                $captured['search'] = [$query, $bindings];

                return [$row];
            },
        );
        $connection->method('selectOne')->willReturnCallback(
            static function (string $query, array $bindings = [], bool $useReadPdo = true) use (&$captured, $row): object {
                $captured['variant'] = [$query, $bindings];

                return $row;
            },
        );

        $catalog = new CommerzCatalogAdapter($connection);
        $search = $catalog->searchProducts($companyId, 'bolt', limit: 20);
        $variant = $catalog->findSellableVariant($companyId, $variantId);

        self::assertSame(1500, $search['items'][0]['unit_minor']);
        self::assertSame($variantId, $variant['variant_id'] ?? null);
        foreach (['search', 'variant'] as $key) {
            [$sql, $bindings] = $captured[$key];
            self::assertStringContainsString('commerce.cmz_price_list_channels plc', $sql);
            self::assertStringContainsString('plc.channel_id = s.channel_id', $sql);
            self::assertStringContainsString('s.company_id = CAST(? AS uuid)', $sql);
            self::assertStringContainsString('pr.currency = COALESCE(s.default_currency, \'RUB\')', $sql);
            self::assertStringContainsString('ORDER BY pl.priority DESC', $sql);
            self::assertStringContainsString('LIMIT 1', $sql);
            self::assertStringNotContainsString(
                'LEFT JOIN commerce.cmz_prices pr ON pr.sellable_ref = (\'variant:\' || v.id::text)',
                $sql,
            );
            self::assertSame($companyId, $bindings[0]);
        }
    }
}
