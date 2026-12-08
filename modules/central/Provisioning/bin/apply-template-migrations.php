<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use FlexCrm\Modules\Provisioning\Domain\ClusterRoleCatalog;
use FlexCrm\Modules\Provisioning\Domain\Migrations\ManifestValidator;
use FlexCrm\Modules\Provisioning\Infrastructure\Migrations\LaravelTenantMigrationExecutor;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\ConsoleDirectPdoHelper;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables;

try {
    $root = dirname(__DIR__, 4);
    require_once dirname(__DIR__).'/src/Domain/ClusterRoleCatalog.php';
    $request = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    $cell = $request['cell'] ?? null;
    $role = is_string($cell) ? (ClusterRoleCatalog::TENANT_ROLE_PREFIXES[$cell] ?? null) : null;
    if ($role === null || getenv('DB_USERNAME') !== $role.'_migrator' || !is_int($request['first'] ?? null)
        || !is_int($request['last'] ?? null) || !is_string($request['manifest'] ?? null) || !is_string($request['hash'] ?? null)
        || !is_string($request['password'] ?? null) || $request['password'] === '') {
        throw new RuntimeException('Invalid template migration worker assignment.');
    }
    require $root.'/apps/'.$cell.'/vendor/autoload.php';
    $provisioning = new ClassLoader();
    $provisioning->addPsr4('FlexCrm\\Modules\\Provisioning\\', dirname(__DIR__).'/src');
    $provisioning->register(false);
    $database = ConsoleDirectPdoHelper::requireEnv('DB_DATABASE');
    if (preg_match(LaravelTenantMigrationExecutor::STAGING_DATABASE_REGEX, $database) !== 1) {
        throw new RuntimeException('Template migrations require a versioned staging database.');
    }
    $manifest = (new ManifestValidator())->validateFromWorkspace($root, $request['manifest']);
    if (!hash_equals($request['hash'], hash('sha256', json_encode($manifest, JSON_THROW_ON_ERROR)))) {
        throw new RuntimeException('The migration manifest changed after the build began.');
    }
    $migrator = $role.'_migrator';
    $pdo = ConsoleDirectPdoHelper::connect(ConsoleDirectPdoHelper::requireEnv('DB_HOST'), ConsoleDirectPdoHelper::requireEnv('DB_PORT'),
        $database, $migrator, $request['password'], ConsoleDirectPdoHelper::resolveSslMode());
    unset($request['password']);
    $guard = $pdo->query(<<<'SQL'
        SELECT NOT d.datistemplate AND NOT EXISTS (
            SELECT FROM pg_catalog.pg_roles r WHERE r.rolname ~ '_(runtime|worker)$'
              AND pg_catalog.has_database_privilege(r.oid, d.oid, 'CONNECT')
        ) FROM pg_catalog.pg_database d WHERE d.datname = pg_catalog.current_database()
        SQL);
    if (!ClusterRoleCatalog::asBool($guard->fetchColumn())) {
        throw new RuntimeException('Staging database is published or accepts application connections.');
    }
    $app = require $root.'/apps/'.$cell.'/bootstrap/app.php';
    // The supervisor supplies the entire build environment. A cell .env may contain other runtime credentials.
    $app->instance(LoadEnvironmentVariables::class, new class extends LoadEnvironmentVariables {
        public function bootstrap(Application $app): void {}
    });
    $app->make(Kernel::class)->bootstrap();
    // Packaged schema writers use the cell's pgsql connection and must share the executor's transaction.
    $app->make('config')->set('provisioning.staging_database', $database);
    if ($cell === 'ai') {
        $app->instance(\Proxyma\Database\HostMigrationTransaction::class, new \Proxyma\Database\HostMigrationTransaction('tenant_direct', 'ai_pxm'));
    }
    if (in_array($cell, ['files', 'messenger', 'feed'], true)) {
        $manager = $app->make('db');
        $manager->extend('tenant_direct', static fn () => $manager->connection('pgsql'));
    }
    $report = (new LaravelTenantMigrationExecutor())->executePending(
        static function (string $db, string $role) use ($database, $migrator, $pdo): PDO {
            if ($db !== $database || $role !== $migrator) {
                throw new RuntimeException('Migration connection falls outside this worker assignment.');
            }
            return $pdo;
        },
        $database, $manifest, $root, templateBatch: ['cell' => $cell, 'first' => $request['first'], 'last' => $request['last']],
    );
    echo $report['applied_count'], "\n";
} catch (Throwable $failure) {
    fwrite(STDERR, $failure->getMessage()."\n");
    exit(1);
}
