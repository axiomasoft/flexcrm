<?php

declare(strict_types=1);

namespace FlexCrm\Tests\OfficeFiles\Feature\Tenancy;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\Tenancy\CellHttpTenantAdmission;
use FlexChassis\Testing\PostgresAdmin;
use FlexChassis\Testing\TestGuardConfig;
use FlexChassis\Testing\TestResourceGuard;
use FlexCrm\Files\FilesDriveAdmission;
use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use Illuminate\Container\Container;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\Routing;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Enums\ContextKind;

final class FilesDriveAdmissionTest extends TestCase
{
    public function testTwoKernelsAndLocalFenceBeforeCollectionRead(): void
    {
        $previous = Container::getInstance();
        $origin = getenv('FLEXCRM_CRM_WIRE_ORIGIN');
        $ca = getenv('FLEXCRM_CRM_WIRE_CA');
        $process = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', '-r', <<<'PHP'
            require 'tools/vendor/autoload.php';
            (new PHPUnit\TextUI\Configuration\Builder())->build(['phpunit', '--no-configuration']);
            require 'apps/crm/vendor/autoload.php';
            require 'apps/crm/tests/Feature/Tenancy/FilesDriveAdmissionTest.php';
            FlexCrm\Tests\CrmCore\Feature\Tenancy\FilesDriveAdmissionTest::serve();
            PHP], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $pipes, dirname(__DIR__, 5),
            array_replace(getenv(), [
                'DB_USERNAME' => 'crm_core_runtime', 'DB_PASSWORD' => getenv('FLEXCRM_DB_PASSWORD_CRM_CORE_RUNTIME'),
                'TEST_SERVICE_PATH' => dirname(__DIR__, 5).'/apps/crm',
                'TEST_FRAMEWORK_AUTOLOAD' => dirname(__DIR__, 5).'/apps/crm/vendor/autoload.php',
                'APP_PACKAGES_CACHE' => getenv('APP_PACKAGES_CACHE').'.crm',
                'APP_SERVICES_CACHE' => getenv('APP_SERVICES_CACHE').'.crm',
            ]));
        try {
            $fixture = json_decode(fgets($pipes[1]), true, flags: JSON_THROW_ON_ERROR);
            $database = $fixture['database'];
            $guard = TestGuardConfig::forPrefix('flexcrm');
            $host = getenv('TEST_PGHOST');
            self::assertIsString($host);
            $guard->assertEnvironmentAndHost($host);
            $port = filter_var(getenv('TEST_PGPORT'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
            self::assertIsInt($port);
            $catalog = (new PostgresAdmin($host, (string) $port, getenv('TEST_PGMAINTENANCE_DB'),
                getenv('TEST_PGUSERNAME'), getenv('TEST_PGPASSWORD') ?: ''))->catalog();
            $owned = (new TestResourceGuard($guard, $catalog))->assertOwnedDestructiveTarget($database);
            self::assertSame('account', $owned['kind']);
            putenv('FLEXCRM_CRM_WIRE_ORIGIN='.$fixture['origin']);
            putenv('FLEXCRM_CRM_WIRE_CA='.$fixture['mount'].'/ca.pem');
            $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
            $kernel = $app->make(Kernel::class);
            $kernel->bootstrap();
            $app['config']->set([
                'runtime.tenant_binding' => $fixture['binding'], 'files.wire_key_directory' => $fixture['mount'],
                'database.connections.pgsql.url' => null,
                'database.connections.pgsql.host' => $host,
                'database.connections.pgsql.port' => $port,
                'database.connections.pgsql.database' => $database,
            ]);
            $app['db']->purge('pgsql');
            $identity = $app['db']->connection('pgsql')->getPdo()->query(<<<'SQL'
                SELECT current_database() AS database_name, session_user AS runtime_role, oid
                FROM pg_catalog.pg_database WHERE datname = current_database()
                SQL)->fetch(\PDO::FETCH_ASSOC);
            self::assertSame($database, $identity['database_name'] ?? null);
            self::assertSame('office_files_runtime', $identity['runtime_role'] ?? null);
            self::assertSame($owned['oid'], (int) ($identity['oid'] ?? 0));
            self::assertTrue($kernel->hasMiddleware(FilesDriveAdmission::class));
            $observed = [];
            $app['events']->listen(Routing::class, function (Routing $event) use ($app, &$observed, $fixture): void {
                [$scope, $principal] = RequireFilesScope::resolve($event->request);
                self::assertInstanceOf(FilesDrivePrincipal::class, $principal);
                self::assertSame($fixture['company'], $scope->scopeId);
                self::assertSame($fixture['role'], $scope->activeRoleId);
                self::assertSame([$scope->scopeId], $scope->visibleScopeIds);
                self::assertTrue($principal->can(FilesDrivePrincipal::READ));
                self::assertFalse($principal->can('files.objects.read'));
                self::assertFalse($principal->can('office_files.company_drive.write'));
                $db = $app['db']->connection('pgsql');
                self::assertSame(0, $db->transactionLevel());
                try {
                    $principal->assertCurrent($db);
                    self::fail('Accepted an unscoped connection');
                } catch (AccessDeniedHttpException) {
                    self::assertSame(0, $db->transactionLevel());
                }
                self::assertFalse($principal->mayAdvertiseCreate());
                self::assertFalse($principal->can(FilesDrivePrincipal::WRITE));
                self::assertFalse($principal->can(FilesDrivePrincipal::PERSONAL));
                self::assertCount(8, $principal->versions);
                self::assertNull($scope->activeRoleSlug);
                $observed[] = $principal;
                $app->make(OfficeFilesTransactionContext::class)->run($db, $scope, static function (Connection $tx) use ($principal, $db): void {
                    self::assertSame($db->getRawPdo(), $tx->getRawPdo());
                    self::assertSame('office_files_runtime', $tx->scalar('SELECT session_user', [], false));
                    self::assertSame($principal->scope->scopeId, $tx->scalar("SELECT current_setting('vaulter.tenant_id')", [], false));
                    self::assertFalse($tx->scalar("SELECT has_table_privilege(session_user, 'access.roles', 'SELECT')", [], false));
                    $principal->assertCurrent($tx);
                });
            });
            $make = static fn (string $method = 'GET'): Request => Request::create('/api/v1/drives?per_page=1', $method, server: [
                'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$fixture['assertion'],
                'HTTP_FLEXCRM_COMPANY_ID' => $fixture['company'], 'HTTP_FLEXCRM_ACTIVE_ROLE' => $fixture['role'],
            ]);
            $clean = static function (Request $request) use ($app): void {
                self::assertFalse($request->attributes->has(ScopeContext::class));
                self::assertFalse($request->attributes->has(FilesDrivePrincipal::class));
                self::assertFalse($request->attributes->has(CellHttpTenantAdmission::SELECTION_ATTRIBUTE));
                self::assertSame(ContextKind::Missing, $app->make(TenantRuntime::class)->current()->kind);
                self::assertSame(0, $app['db']->connection('pgsql')->transactionLevel());
            };

            self::assertSame(403, $kernel->handle($make('POST'))->getStatusCode());
            $request = $make();
            fwrite($pipes[0], "admit\n");
            $response = $kernel->handle($request);
            self::assertSame(200, $response->getStatusCode());
            self::assertSame('application/json', $response->headers->get('Content-Type'));
            self::assertSame(['data' => [], 'meta' => ['next_cursor' => null, 'per_page' => 1]],
                json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR));
            $clean($request);
            self::assertCount(1, $observed);
            self::assertFalse($observed[0]->can(FilesDrivePrincipal::READ));

            foreach (['replay', 'tamper', 'wrong-company', 'wrong-role', 'preview-wrong-route'] as $mode) {
                $request = $make();
                if ($mode === 'wrong-company') {
                    $request->headers->set('FlexCrm-Company-Id', UuidV7::generate());
                } elseif ($mode === 'wrong-role') {
                    $request->headers->set('FlexCrm-Active-Role', UuidV7::generate());
                }
                fwrite($pipes[0], $mode."\n");
                self::assertSame(403, $kernel->handle($request)->getStatusCode(), $mode);
                $clean($request);
                self::assertCount(1, $observed);
            }

            $request = $make();
            $auth = $app['auth']->userResolver();
            fwrite($pipes[0], "throw\n");
            try {
                $app->make(FilesDriveAdmission::class)->handle($request, static function (Request $request): never {
                    self::assertTrue($request->user()->can(FilesDrivePrincipal::READ));
                    throw new RuntimeException('downstream');
                });
                self::fail('Downstream exception swallowed');
            } catch (RuntimeException $error) {
                self::assertSame('downstream', $error->getMessage());
            }
            self::assertNull($request->user());
            self::assertSame($auth, $app['auth']->userResolver());
            $clean($request);

            // Each owner-side change happens after signing and before delivery to Files.
            $count = count($observed);
            foreach (['lock', 'session', 'access', 'scope', 'hierarchy', 'policy', 'revoke', 'after-revoke'] as $mode) {
                $request = $make();
                fwrite($pipes[0], $mode."\n");
                self::assertSame(403, $kernel->handle($request)->getStatusCode(), $mode);
                $clean($request);
                if ($mode !== 'after-revoke') {
                    ++$count;
                }
                self::assertCount($count, $observed, $mode);
            }
        } finally {
            fclose($pipes[0]);
            fclose($pipes[1]);
            $exit = proc_close($process);
            putenv($origin === false ? 'FLEXCRM_CRM_WIRE_ORIGIN' : 'FLEXCRM_CRM_WIRE_ORIGIN='.$origin);
            putenv($ca === false ? 'FLEXCRM_CRM_WIRE_CA' : 'FLEXCRM_CRM_WIRE_CA='.$ca);
            HandleExceptions::flushState($this);
            Container::setInstance($previous);
        }
        self::assertSame(0, $exit);
    }
}
