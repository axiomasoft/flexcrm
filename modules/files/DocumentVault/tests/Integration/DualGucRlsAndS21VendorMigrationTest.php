<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Tests;

use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexCrm\Modules\DocumentVault\Infrastructure\Crypto\FlexCrmKeyManagement;
use FlexCrm\Modules\DocumentVault\Application\Actions\CompleteVaultUploadAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\CreateTusUploadAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\IssueDownloadGrantAction;
use FlexCrm\Modules\DocumentVault\Presentation\Streaming\HandleTusUploadController;
use FlexCrm\Modules\DocumentVault\Presentation\Streaming\StreamVaultFileController;
use FlexCrm\Modules\DocumentVault\Infrastructure\Storage\S3ConditionalPutProbe;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\Repositories\PreparedBlobStore;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\VaulterCoreTables;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Encryption\Encrypter as EncrypterContract;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Routing\Router;
use Vaulter\Kernel as VaulterKernel;
use Vaulter\Media\Contracts\Cas\BlobStore;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\WithEnvironmentVariable;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Vaulter\Configuration\VaulterOptions;

final class DualGucRlsAndS21VendorMigrationTest extends TestCase
{
    public function testBothTenantGucsUseVerifiedCompanyInOneStatement(): void
    {
        $scope = OfficeFilesTransactionContext::forCompany(FilesTestScope::forCompany());
        ['sql' => $sql, 'bindings' => $bindings] = TenantSqlTransaction::buildContextCte($scope);
        self::assertStringContainsString('FROM public.tenant_binding', $sql);
        self::assertStringContainsString('AS ext_0', $sql);
        foreach (['flexcrm.company_id', 'vaulter.tenant_id'] as $guc) {
            $index = array_search($guc, $bindings, true);
            self::assertIsInt($index);
            self::assertSame(FilesTestScope::COMPANY, $bindings[$index + 1]);
        }
        self::assertSame('tenant_id', $scope->scopeDescriptor->columnName());
    }

    public function testCoreConfigContainsExactClosedKeysAndDisablesVendorMigrations(): void
    {
        $path = dirname(__DIR__, 5).'/apps/files';
        $options = require $path.'/config/vaulter.php';
        $packman = require $path.'/config/packman.php';
        self::assertSame([
            'database', 'ids', 'tenancy', 'security', 'modules', 'routes',
            'outbox', 'idempotency', 'schedule', 'observability', 'models',
        ], array_keys($options));
        self::assertFalse(VaulterOptions::fromArray($options)->modules['webhooks']);
        self::assertFalse($packman['schema']['auto_load_migrations']);
        self::assertCount(31, array_unique(array_merge(...array_values(VaulterCoreTables::GROUPS))));
    }

    #[Group('files-app')]
    public function testBootedMigratorDoesNotRegisterVendorPaths(): void
    {
        $app = require dirname(__DIR__, 5).'/apps/files/bootstrap/app.php';
        try {
            $app->make(Kernel::class)->bootstrap();
            $vaulter = $app->make(VaulterKernel::class);
            self::assertTrue($vaulter->isValid(), implode(' | ', $vaulter->reasons()));
            foreach (['core', 'media', 'drive', 'documents'] as $module) {
                self::assertTrue($vaulter->isActive($module), $module);
            }
            $routes = array_map(static fn ($route): string => $route->uri(), $app->make(Router::class)->getRoutes()->getRoutes());
            self::assertContains('api/v1/files/stream/{grant}', $routes);
            self::assertContains('api/v1/files/uploads/complete', $routes);
            self::assertContains('api/v1/files/uploads/tus/{upload}', $routes);
            $app->instance(FlexCrmKeyManagement::class, new FlexCrmKeyManagement(
                FilesTestScope::COMPANY,
                [FilesTestScope::COMPANY => random_bytes(32)],
            ));
            $app->instance(EncrypterContract::class, new Encrypter(random_bytes(32), 'aes-256-cbc'));
            self::assertInstanceOf(PreparedBlobStore::class, $app->make(BlobStore::class));
            foreach ([
                IssueDownloadGrantAction::class,
                CreateTusUploadAction::class,
                CompleteVaultUploadAction::class,
                StreamVaultFileController::class,
                HandleTusUploadController::class,
            ] as $handler) {
                self::assertInstanceOf($handler, $app->make($handler));
            }
            foreach ($app->make('migrator')->paths() as $path) {
                self::assertDoesNotMatchRegularExpression('~/(?:vendor/axiomasoft|\.private(?:-vendor)?)/~', $path);
            }
            self::assertFalse($app->make('config')->get('packman.schema.auto_load_migrations'));
        } finally {
            $app->flush();
            HandleExceptions::flushState($this);
        }
    }

    #[Group('files-app')]
    #[WithEnvironmentVariable('APP_RUNNING_IN_CONSOLE', 'false')]
    public function testHttpBootDoesNotResolveTheS3Probe(): void
    {
        $app = require dirname(__DIR__, 5).'/apps/files/bootstrap/app.php';
        try {
            $app->booting(static function () use ($app): void {
                $app->singleton(S3ConditionalPutProbe::class, static fn () => throw new RuntimeException('S3 probe resolved during HTTP boot.'));
            });
            $app->make(HttpKernel::class)->bootstrap();
            self::assertFalse($app->runningInConsole());
            self::assertTrue($app->isBooted());
        } finally {
            $app->flush();
            HandleExceptions::flushState($this);
        }
    }

    public function testNginxAndMigrationsEnforceHardeningAndDownGuards(): void
    {
        $root = dirname(__DIR__, 5);
        $nginx = file_get_contents($root.'/docker/nginx/files.conf');
        self::assertIsString($nginx);
        foreach ([
            'location ^~ /_internal_files/',
            'internal;',
            'alias /var/lib/vaulter/delivery/;',
            'disable_symlinks on;',
            'if_modified_since off;',
            'max_ranges 1;',
            'open_file_cache off;',
            'location ~ ^/api/v1/files/stream/',
            'php8.6-fpm-stream.sock',
            'fastcgi_buffering off;',
            'fastcgi_read_timeout 300s;',
            'gzip off;',
            'proxy_ignore_headers X-Accel-Redirect X-Accel-Expires X-Accel-Limit-Rate X-Accel-Buffering;',
            'Cache-Control "private, no-store" always;',
            'X-Content-Type-Options "nosniff" always;',
            'Content-Security-Policy "default-src \'none\'; sandbox" always;',
        ] as $directive) {
            self::assertStringContainsString($directive, $nginx);
        }

        $mig1 = file_get_contents($root.'/apps/files/database/migrations/2026_05_01_000001_create_vaulter_core_media_drive_documents_tables.php');
        $mig2 = file_get_contents($root.'/apps/files/database/migrations/2026_05_01_000002_add_vaulter_core_concurrent_indexes.php');
        self::assertIsString($mig1);
        self::assertIsString($mig2);
        self::assertStringContainsString('MigrationDownGuard::assertAllowed', $mig1);
        self::assertStringContainsString("flexcrm.company_mode', true)) = 'system'", $mig1);
        self::assertStringContainsString('MigrationDownGuard::assertAllowed', $mig2);
    }

    #[Group('live-postgres')]
    public function testScanRequestPoliciesUseTheTenantOfTheReferencedObligation(): void
    {
        $dsn = getenv('FILES_RLS_TEST_DSN') ?: throw new RuntimeException('Set FILES_RLS_TEST_DSN to an isolated migrated PG 19 database.');
        $db = new \PDO($dsn, 'office_files_runtime', getenv('FILES_RLS_TEST_PASSWORD') ?: null);
        $foreignKey = $db->query(<<<'SQL'
            SELECT pg_get_constraintdef(oid) FROM pg_catalog.pg_constraint
             WHERE conrelid = 'files.v_scan_requests'::regclass AND contype = 'f'
               AND confrelid = 'files.v_scan_obligations'::regclass
            SQL)->fetchColumn();
        self::assertStringContainsString('FOREIGN KEY (obligation_id)', $foreignKey);
        $policies = $db->query(<<<'SQL'
            SELECT cmd, qual, with_check FROM pg_catalog.pg_policies
             WHERE schemaname = 'files' AND tablename = 'v_scan_requests' AND 'office_files_runtime' = ANY(roles)
               AND permissive = 'PERMISSIVE' ORDER BY cmd
            SQL)->fetchAll(\PDO::FETCH_ASSOC);
        self::assertSame(['DELETE', 'INSERT', 'SELECT', 'UPDATE'], array_column($policies, 'cmd'));
        foreach ($policies as $policy) {
            foreach (array_filter([$policy['qual'], $policy['with_check']]) as $predicate) {
                self::assertStringContainsString('v_scan_obligations', $predicate);
                self::assertStringContainsString('obligation_id', $predicate);
                self::assertStringContainsString('tenant_id', $predicate);
            }
        }
    }

    #[Group('live-postgres')]
    public function testLegalHoldLifecycleAndRuntimePoliciesCoexist(): void
    {
        $dsn = getenv('FILES_RLS_TEST_DSN') ?: throw new RuntimeException('Set FILES_RLS_TEST_DSN to an isolated migrated PG 19 database.');
        $db = new \PDO($dsn, 'office_files_runtime', getenv('FILES_RLS_TEST_PASSWORD') ?: null);
        $policies = $db->query(<<<'SQL'
            SELECT roles::text || ':' || cmd FROM pg_catalog.pg_policies
             WHERE schemaname = 'files' AND tablename = 'doc_legal_holds_events' AND cmd IN ('SELECT', 'INSERT')
            SQL)->fetchAll(\PDO::FETCH_COLUMN);
        sort($policies);
        self::assertSame([
            '{office_files_maintenance}:SELECT', '{office_files_owner}:INSERT',
            '{office_files_runtime,office_files_worker}:INSERT', '{office_files_runtime,office_files_worker}:SELECT',
        ], $policies);
    }

    #[Group('live-postgres')]
    public function testCompanyBSeesNoVaulterRowsOwnedByCompanyA(): void
    {
        $dsn = getenv('FILES_RLS_TEST_DSN') ?: throw new RuntimeException('Set FILES_RLS_TEST_DSN to an isolated migrated PG 19 database.');
        $password = getenv('FILES_RLS_TEST_PASSWORD') ?: throw new RuntimeException('Set FILES_RLS_TEST_PASSWORD for office_files_runtime.');
        $db = new \PDO($dsn, 'office_files_runtime', $password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        self::assertSame('office_files_runtime', $db->query('SELECT current_user')->fetchColumn());
        self::assertGreaterThanOrEqual(190000, (int) $db->query('SHOW server_version_num')->fetchColumn());
        $db->beginTransaction();
        try {
            foreach ([FilesTestScope::COMPANY, FilesTestScope::OTHER_COMPANY] as $company) {
                $bind = $db->prepare("SELECT pg_catalog.set_config('flexcrm.company_id', ?, true), pg_catalog.set_config('vaulter.tenant_id', ?, true)");
                $bind->execute([$company, $company]);
                foreach (['v_drives', 'v_nodes', 'v_blobs'] as $table) {
                    $rows = $db->prepare("SELECT count(*) FROM files.{$table} WHERE tenant_id = ?");
                    $rows->execute([FilesTestScope::COMPANY]);
                    $count = (int) $rows->fetchColumn();
                    if ($company === FilesTestScope::COMPANY) {
                        self::assertGreaterThan(0, $count, 'The fixture must include Company A rows in '.$table);
                    } else {
                        self::assertSame(0, $count, $table);
                    }
                }
            }
        } finally {
            $db->rollBack();
        }
    }
}
