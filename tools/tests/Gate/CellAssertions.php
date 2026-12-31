<?php

declare(strict_types=1);

namespace FlexCrm\Gate\Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\TestCase;

trait BootAssertions
{
    public function testLockedPathAutoloadMatchesThePinnedSources(): void
    {
        $base = static::CELL_PATH;
        $lock = json_decode(file_get_contents($base.'/composer.lock'), true, flags: JSON_THROW_ON_ERROR);
        $checked = 0;
        foreach (array_merge($lock['packages'], $lock['packages-dev']) as $package) {
            if (($package['dist']['type'] ?? null) !== 'path') {
                continue;
            }

            $path = $base.'/'.$package['dist']['url'];
            $manifest = json_decode(file_get_contents($path.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($package['name'], $manifest['name']);
            self::assertEquals($manifest['autoload'] ?? [], $package['autoload'] ?? [], $package['name']);
            foreach ($package['autoload']['files'] ?? [] as $file) {
                self::assertFileExists($path.'/'.$file, $package['name']);
            }
            ++$checked;
        }
        self::assertGreaterThan(0, $checked);
    }

    public function testBootIsIsolatedAndLoadsNoVendorMigrations(): void
    {
        $base = realpath(static::CELL_PATH);
        $cacheDir = $base.'/bootstrap/cache';
        if (!is_dir($cacheDir)) {
            mkdir($cacheDir, 0775, true);
        }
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
        $siblingProviders = [];
        foreach ($modules['modules'] as $module) {
            if ($module['cell'] === $service['id']) {
                continue;
            }
            $siblingProviders[] = $module['namespace'].'\\'.$module['id'].'ServiceProvider';
        }
        if ($siblingProviders !== []) {
            $probe = proc_open(
                array_merge(
                    [PHP_BINARY, '-r', 'require $argv[1]; foreach (array_slice($argv, 2) as $c) { if (class_exists($c)) { fwrite(STDERR, $c); exit(1); } }', $base.'/vendor/autoload.php'],
                    $siblingProviders,
                ),
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                $base,
            );
            self::assertIsResource($probe);
            fclose($pipes[0]);
            stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($probe), 'Sibling module provider was autoloaded in isolated cell: '.$err);
        }
        if (!in_array('Audit', $service['modules'] ?? [], true)) {
            self::assertFalse($app->providerIsLoaded(\FlexCrm\Modules\Audit\Infrastructure\EventsAuditServiceProvider::class));
        }
        if (!in_array('Notifications', $service['modules'] ?? [], true)) {
            self::assertFalse($app->providerIsLoaded(\FlexCrm\Modules\Notifications\Infrastructure\NotificationsServiceProvider::class));
        }
        if (!isset($service['processes']['realtime'])) {
            self::assertFalse($app->providerIsLoaded(\Laravel\Reverb\ReverbServiceProvider::class));
        }
        $cellPsr4 = require $base.'/vendor/composer/autoload_psr4.php';
        foreach ($cellPsr4 as $namespace => $prefixPaths) {
            if (!str_starts_with($namespace, 'FlexCrm\\') || $namespace === 'FlexCrm\\Sdk\\') {
                continue;
            }
            foreach ((array) $prefixPaths as $path) {
                $resolved = realpath((string) $path);
                foreach (['central', 'crm', 'files', 'messenger', 'feed', 'ai'] as $other) {
                    if ($other !== $service['id'] && $resolved !== false) {
                        self::assertStringNotContainsString('/apps/'.$other.'/', $resolved.'/');
                        self::assertStringNotContainsString('/modules/'.$other.'/', $resolved.'/');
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
            self::assertIsString($resource);
            self::assertTenantBinding($db, $target, $resource);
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

    private static function assertTenantBinding(Connection $db, string $target, string $resource): void
    {
        $signedAccount = $target === 'ACCOUNT' && self::hasSignedBindingSchema($db);
        $rows = $db->select($signedAccount
            ? 'SELECT singleton, protocol, owner_id, resource_ref, incarnation, recovery_generation, plane_kind, account_id FROM public.tenant_binding'
            : 'SELECT singleton, protocol, owner_id, resource_ref, incarnation, recovery_generation FROM public.tenant_binding', [], false);
        self::assertCount(1, $rows);
        $binding = $rows[0];
        self::assertTrue($binding->singleton);
        self::assertSame('tenant.binding/1', $binding->protocol);
        self::assertSame('tenant-postgres', $binding->owner_id);
        if ($signedAccount) {
            self::assertSame('tenant_data', $binding->plane_kind);
            self::assertMatchesRegularExpression('/\Aaccount:[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $resource);
            self::assertSame('account:'.$binding->account_id, $resource);
        } else {
            self::assertMatchesRegularExpression('/\Apg:[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $resource);
        }
        self::assertSame($resource, $binding->resource_ref);
        foreach (['incarnation', 'recovery_generation'] as $field) {
            $expected = getenv("FLEXCRM_DB_{$target}_".strtoupper($field));
            self::assertIsString($expected);
            self::assertNotSame('', $expected);
            self::assertSame($expected, $binding->{$field});
        }
    }

    private static function hasSignedBindingSchema(Connection $db): bool
    {
        // Inspect the schema without requiring SELECT on the signing columns.
        $columns = $db->select(<<<'SQL'
            SELECT attname || ':' || pg_catalog.format_type(atttypid, atttypmod) ||
                   CASE WHEN attgenerated = '' THEN '' ELSE ':' || attgenerated::text END AS shape
              FROM pg_catalog.pg_attribute
             WHERE attrelid = 'public.tenant_binding'::regclass AND attnum > 0 AND NOT attisdropped
             ORDER BY attnum
            SQL, [], false);
        $identity = [
            'singleton:boolean', 'protocol:character varying(128)', 'owner_id:character varying(128)',
            'resource_ref:character varying(128)', 'incarnation:character varying(128)', 'recovery_generation:character varying(128)',
        ];
        $shape = array_column($columns, 'shape');
        $signedAccount = $shape === [
            ...$identity, 'binding_id:smallint:s', 'account_id:uuid:s', 'plane_kind:text:s',
            'legal_hold_active:boolean', 'template_version:integer', 'schema_digest:character(64)',
            'schema_digest_signature:text', 'signing_kid:text',
        ];
        if (!$signedAccount) {
            self::assertSame($identity, $shape, 'Unexpected tenant binding schema');
        }

        return $signedAccount;
    }
}
