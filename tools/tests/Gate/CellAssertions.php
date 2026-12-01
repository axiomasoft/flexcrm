<?php

declare(strict_types=1);

namespace FlexCrm\Gate\Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\TestCase;

trait BootAssertions
{
    public function testBootIsIsolatedAndLoadsNoVendorMigrations(): void
    {
        $base = realpath(static::CELL_PATH);
        $service = json_decode(file_get_contents($base.'/service.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('1', getenv('CHASSIS_UNIT_TEST'));
        $app = require $base.'/bootstrap/app.php';
        $restoreHandlers = false;
        $app->afterBootstrapping(\Illuminate\Foundation\Bootstrap\HandleExceptions::class, static function () use (&$restoreHandlers): void {
            $restoreHandlers = true;
        });
        try {
            $app->make(Kernel::class)->bootstrap();
        } finally {
            if ($restoreHandlers) {
                restore_error_handler();
                restore_exception_handler();
            }
        }
        $config = $app->make('config');
        self::assertSame($service['id'], $config->get('runtime.service_id'));
        self::assertFalse($config->get('cache.serializable_classes'));
        self::assertFalse($config->get('packman.schema.auto_load_migrations'));
        foreach (['/up', '/ready'] as $uri) {
            self::assertNotNull($app->make('router')->getRoutes()->match(\Illuminate\Http\Request::create($uri)));
        }
        foreach ($app->make('migrator')->paths() as $path) {
            foreach ([$path, realpath($path) ?: $path] as $resolved) {
                self::assertDoesNotMatchRegularExpression('~(?:^|/)(?:vendor/(?:axiomasoft|knowkit|agentools)/|\.private(?:-vendor)?/)~i',
                    str_replace('\\', '/', $resolved));
            }
        }
        $repo = dirname($base, 2);
        $modules = json_decode(file_get_contents($repo.'/architecture/manifests/modules.json'), true, 512, JSON_THROW_ON_ERROR);
        foreach ($modules['modules'] as $module) {
            if ($module['cell'] === $service['id']) {
                continue;
            }
            $class = $module['namespace'].'\\'.$module['id'].'ServiceProvider';
            if ($service['id'] === 'feed' && $module['id'] === 'Messenger') {
                self::assertFalse($app->providerIsLoaded($class), "Sibling module provider was registered: $class");
            } else {
                self::assertFalse(class_exists($class), "Sibling module provider was autoloaded: $class");
            }
        }
        if ($service['id'] === 'messenger') {
            self::assertFalse($app->providerIsLoaded(\FlexCrm\Modules\Audit\Infrastructure\EventsAuditServiceProvider::class));
        }
        if ($service['id'] === 'feed') {
            self::assertFalse($app->providerIsLoaded(\FlexCrm\Modules\Notifications\Infrastructure\NotificationsServiceProvider::class));
            self::assertFalse($app->providerIsLoaded(\Laravel\Reverb\ReverbServiceProvider::class));
        }
        foreach (\Composer\Autoload\ClassLoader::getRegisteredLoaders() as $loader) {
            foreach ($loader->getPrefixesPsr4() as $namespace => $prefixPaths) {
                if (!str_starts_with($namespace, 'FlexCrm\\')) {
                    continue;
                }
                foreach ($prefixPaths as $path) {
                    $resolved = realpath($path);
                    foreach (['central', 'crm', 'files', 'messenger', 'feed', 'ai'] as $other) {
                        if ($other !== $service['id'] && $resolved !== false) {
                            self::assertStringNotContainsString('/apps/'.$other.'/', $resolved.'/');
                            // Feed borrows the Chatom and realtime client adapters for erasure.
                            if ($service['id'] !== 'feed' || $other !== 'messenger') {
                                self::assertStringNotContainsString('/modules/'.$other.'/', $resolved.'/');
                            }
                        }
                    }
                }
            }
        }
    }
}

trait ComponentAssertions
{
    public function testRuntimeReadinessAndDdlDenial(): void
    {
        $service = json_decode(file_get_contents(static::CELL_PATH.'/service.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(realpath(static::CELL_PATH), realpath(getenv('TEST_SERVICE_PATH') ?: '.'));
        $db = $this->runtimeConnection();
        self::assertSame($service['db']['roles']['runtime'], $db->getConfig('username'));
        self::assertSame(19, intdiv((int) $db->selectOne('SHOW server_version_num', [], false)->server_version_num, 10000));
        $target = $service['id'] === 'central' ? 'CONTROL' : 'ACCOUNT';
        $resource = getenv("FLEXCRM_DB_{$target}_BINDING_REF");
        if ($target === 'ACCOUNT' || ($resource !== false && $resource !== '')) {
            $binding = $db->select('SELECT singleton, protocol, owner_id, resource_ref, incarnation, recovery_generation FROM public.tenant_binding', [], false);
            self::assertCount(1, $binding);
            self::assertTrue($binding[0]->singleton);
            self::assertSame('tenant.binding/1', $binding[0]->protocol);
            self::assertSame('tenant-postgres', $binding[0]->owner_id);
            self::assertIsString($resource);
            self::assertMatchesRegularExpression('/\Apg:[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\z/', $resource);
            self::assertSame($resource, $binding[0]->resource_ref);
            foreach (['incarnation', 'recovery_generation'] as $field) {
                $expected = getenv("FLEXCRM_DB_{$target}_".strtoupper($field));
                self::assertIsString($expected);
                self::assertNotSame('', $expected);
                self::assertSame($expected, $binding[0]->{$field});
            }
        }
        $this->get('/up')->assertOk();
        $this->getJson('/ready')->assertOk()->assertJsonPath('ready', true);
        $schema = $service['db']['schemas'][0];
        $table = $db->selectOne(<<<'SQL'
            SELECT pg_catalog.format('%I.%I', n.nspname, c.relname) AS qualified
              FROM pg_catalog.pg_class c JOIN pg_catalog.pg_namespace n ON n.oid=c.relnamespace
             WHERE n.nspname=? AND c.relkind='r' AND pg_catalog.pg_get_userbyid(c.relowner)<>current_user
             ORDER BY c.relname LIMIT 1
            SQL, [$schema], false);
        self::assertNotNull($table, 'Acceptance requires a migration-owned table');
        $probe = '"'.$schema.'"."component_acl_'.bin2hex(random_bytes(8)).'"';
        foreach (['CREATE TABLE '.$probe.' (id integer)', 'DROP TABLE '.$table->qualified] as $statement) {
            $db->beginTransaction();
            try {
                $db->statement($statement);
                TestCase::fail('A runtime login executed protected DDL');
            } catch (QueryException $error) {
                self::assertSame('42501', (string) $error->getCode());
            } finally {
                $db->rollBack();
            }
        }
    }
}
