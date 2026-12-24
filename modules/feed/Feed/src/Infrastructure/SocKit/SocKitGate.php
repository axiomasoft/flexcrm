<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\SocKit;

use Composer\InstalledVersions;
use FlexCrm\Modules\Feed\Contracts\CompanyFeedStore;
use FlexCrm\Modules\Feed\Infrastructure\Repositories\FeedSchema;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Migrations\Migrator;
use SocKit\Configuration\SocKitConfig;
use SocKit\Operations\Contracts\{MutationAuthorityFence, OutboxResourceGuard, OwnerTransactionRunner};
use SocKit\Posts\Contracts\MediaResolver;
use SocKit\Posts\Posts;
use SocKit\Schema\Internal\ReadinessCatalog;
use SocKit\Surfaces\Contracts\{TargetResolver, TargetWriteFence};
use SocKit\Surfaces\SurfaceInstances;
use Symfony\Component\Console\Output\BufferedOutput;
use Throwable;

final readonly class SocKitGate
{
    public function __construct(
        private Repository $config,
        private DatabaseManager $database,
        private Container $container,
        private Kernel $artisan,
    ) {}

    /** @return array{driver:string,rls_mode:string,gates:array<string,array{passed:bool,reason:string}>} */
    public function inspect(): array
    {
        $mode = $this->config->get('sockit.storage.rls_mode');
        $db = $this->database->connection('pgsql');
        $gates = [
            'G1' => $this->check($this->requiredApis(...), 'Pinned SocKit APIs available', 'Pinned SocKit APIs unavailable'),
            'G2' => $this->check(fn (): bool => $mode === 'enforced' && $this->rlsReady($db),
                'Installed panel and host RLS verified', 'Installed panel or host RLS qualification failed'),
            'G3' => $this->check(fn (): bool => $this->storageReady($db),
                'Migration discovery and catalog boundaries verified', 'Migration discovery or catalog boundaries failed'),
            'G4' => $this->check($this->resolversReady(...),
                'Host authorization, resource and fence SPIs resolve', 'Required host SPI bindings unavailable'),
            'G5' => $this->check(
                fn (): bool => $db->transactionLevel() === 0
                    && $this->container->make(CompanyFeedStore::class)->driver() === 'sockit',
                'Host publication invokes SocKit outside outer database transactions (Tx1 -> Tx2)',
                'SocKit outer transaction boundary or driver verification failed',
            ),
            'G6' => $this->doctor(),
        ];

        return [
            'driver' => array_all($gates, static fn (array $gate): bool => $gate['passed']) ? 'sockit' : 'unready',
            'rls_mode' => $mode === 'enforced' ? $mode : 'unverified',
            'gates' => $gates,
        ];
    }

    public function requireOwnerRunner(): void
    {
        if (!$this->requiredApis()) {
            throw new \LogicException('The verified SocKit owner runner is unavailable.');
        }
    }

    private function requiredApis(): bool
    {
        $path = base_path('composer.json');
        if (!is_file($path)) {
            return false;
        }
        $manifest = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        foreach (['sockit', 'sockit-groups', 'sockit-posts', 'sockit-reactions'] as $name) {
            $package = 'axiomasoft/'.$name;
            if (!InstalledVersions::isInstalled($package) || !isset($manifest['require'][$package])
                || InstalledVersions::getPrettyVersion($package) !== $manifest['require'][$package]) {
                return false;
            }
        }

        return interface_exists(OwnerTransactionRunner::class)
            && $this->container->bound(OwnerTransactionRunner::class)
            && $this->container->make(OwnerTransactionRunner::class) instanceof FeedOwnerTransactionRunner
            && $this->container->bound(MutationAuthorityFence::class)
            && $this->container->make(MutationAuthorityFence::class) instanceof FeedMutationAuthorityFence
            && method_exists(SurfaceInstances::class, 'get')
            && method_exists(Posts::class, 'readMany') && method_exists(Posts::class, 'erase')
            && interface_exists(OutboxResourceGuard::class);
    }

    private function rlsReady(Connection $db): bool
    {
        return $db->transaction(static function () use ($db): bool {
            $db->unprepared('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
            FeedSchema::requirePostgres19($db);
            [$schema, $physical] = SocKitPanelMigration::compile($db);
            $db->unprepared('SET LOCAL search_path = pg_catalog');
            $problems = (new ReadinessCatalog())->inspect($db->getPdo(), $physical->toArray(), $schema->digest,
                'enforced', 'feed_runtime');
            $tables = FeedSchema::TABLES;
            $placeholders = implode(', ', array_fill(0, count($tables), '?'));
            $protected = $db->scalar(
                "SELECT count(*) FROM pg_catalog.pg_class c JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                 WHERE n.nspname = 'feed' AND c.relname IN ({$placeholders}) AND c.relrowsecurity AND c.relforcerowsecurity
                 AND (SELECT count(DISTINCT p.polcmd) FROM pg_catalog.pg_policy p WHERE p.polrelid = c.oid
                    AND p.polcmd IN ('r', 'a', 'w', 'd')) = 4",
                $tables,
                false,
            );

            return $problems === [] && (int) $protected === count($tables);
        });
    }

    private function storageReady(Connection $db): bool
    {
        if ($this->config->get('packman.schema.auto_load_migrations') !== false
            || array_any($this->container->make(Migrator::class)->paths(), static fn (string $path): bool =>
                preg_match('~(?:^|/)(?:vendor|\.private-vendor)(?:/|$)~', $path) === 1)) {
            return false;
        }

        return $db->scalar(<<<'SQL'
            SELECT NOT EXISTS (
                SELECT 1 FROM pg_catalog.pg_class c JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                WHERE n.nspname = 'public' AND c.relkind IN ('r', 'p', 'v', 'm', 'f', 'S')
                  AND c.relname <> 'tenant_binding'
            ) AND NOT EXISTS (
                SELECT 1 FROM pg_catalog.pg_constraint key
                JOIN pg_catalog.pg_class src ON src.oid = key.conrelid
                JOIN pg_catalog.pg_class dst ON dst.oid = key.confrelid
                WHERE key.contype = 'f' AND src.relnamespace = 'feed'::regnamespace
                  AND src.relnamespace <> dst.relnamespace
            )
            SQL, [], false) === true;
    }

    private function resolversReady(): bool
    {
        foreach (SocKitConfig::resolverContracts() as $contract) {
            if (!$this->container->make($contract) instanceof $contract) {
                return false;
            }
        }

        return $this->container->make(TargetResolver::class) instanceof TargetWriteFence
            && $this->container->make(MediaResolver::class) instanceof MediaResolver
            && $this->container->make(FlexCrmOutboxResourceGuard::class) instanceof OutboxResourceGuard;
    }

    /** @return array{passed: bool, reason: string} */
    private function doctor(): array
    {
        $output = new BufferedOutput();
        try {
            $exit = $this->artisan->call('sockit:doctor', ['--panel' => FeedPanelProvider::ID, '--json' => true], $output);
            $report = json_decode($output->fetch(), true, flags: JSON_THROW_ON_ERROR);
            $status = $report['status'] ?? null;
            if ($exit === 0 && in_array($status, ['ready', 'configured'], true)) {
                return ['passed' => true, 'reason' => 'Doctor passed and SocKit panel is '.$status];
            }
            $error = $report['errors'][0] ?? 'unready';
            $reason = 'Doctor failed: '.$error;
        } catch (Throwable) {
            $reason = 'Doctor could not inspect the panel';
        }

        return ['passed' => false, 'reason' => $reason];
    }

    /** @param callable(): bool $probe
     * @return array{passed: bool, reason: string} */
    private function check(callable $probe, string $success, string $failure): array
    {
        try {
            if ($probe()) {
                return ['passed' => true, 'reason' => $success];
            }
        } catch (Throwable) {
            // Diagnostics may run before storage and the pinned dependencies are installed.
        }

        return ['passed' => false, 'reason' => $failure];
    }
}
