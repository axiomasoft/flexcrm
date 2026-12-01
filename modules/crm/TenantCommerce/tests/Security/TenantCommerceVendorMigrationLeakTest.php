<?php

declare(strict_types=1);

namespace FlexCrm\Modules\TenantCommerce\Tests\Security;

use Commerz\Schema\CommerzSchemaSets;
use Illuminate\Contracts\Console\Kernel;
use Packman\Schema\Contracts\Migration\SchemaSets;
use Packman\Schema\Enums\SchemaScope;
use PHPUnit\Framework\TestCase;

final class TenantCommerceVendorMigrationLeakTest extends TestCase
{
    public function test_crm_boot_declares_all_tenant_schema_sets_without_vendor_paths(): void
    {
        $root = dirname(__DIR__, 5);
        $app = require $root.'/apps/crm/bootstrap/app.php';
        try {
            $app->make(Kernel::class)->bootstrap();

            $paths = CommerzSchemaSets::migrationPaths($app);
            self::assertCount(10, $paths);
            foreach ($app->make(SchemaSets::class)->all() as $set) {
                if (str_starts_with($set->package, 'axiomasoft/commerz')) {
                    self::assertSame(SchemaScope::Tenant, $set->scope);
                }
            }
            foreach ($app->make('migrator')->paths() as $path) {
                self::assertNotContains(realpath($path), array_map(realpath(...), $paths));
                self::assertDoesNotMatchRegularExpression('~/(?:vendor|\.private-vendor)/.*commerz~', $path);
            }
            self::assertSame(30, count(array_filter($app->make('router')->getRoutes()->getRoutes(),
                static fn ($route): bool => str_starts_with($route->uri(), 'api/v1/commerce/'))));
        } finally {
            restore_error_handler();
            restore_exception_handler();
        }
    }

    public function test_crm_source_and_dependency_rules_have_no_reverse_commerce_edge(): void
    {
        $root = dirname(__DIR__, 5);
        $rules = file_get_contents($root.'/tools/deptrac/modules-crm.yaml');
        self::assertDoesNotMatchRegularExpression('/^    Crm_\w+: .*TenantCommerce/m', $rules);
        self::assertMatchesRegularExpression('/^    TenantCommerce_Internal: .*Crm_Contracts/m', $rules);
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/modules/crm/Crm/src'));
        foreach ($files as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                self::assertStringNotContainsString('FlexCrm\\Modules\\TenantCommerce\\', file_get_contents($file->getPathname()));
            }
        }
    }
}
