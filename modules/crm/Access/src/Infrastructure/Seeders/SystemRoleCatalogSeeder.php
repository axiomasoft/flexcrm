<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\Seeders;

use FlexCrm\Modules\Access\Application\Services\PermissionCatalogCompilationPass;
use FlexCrm\Modules\Access\Application\Services\TenantPermissionCatalogSynchronizer;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionCatalog;
use FlexCrm\Modules\Access\Infrastructure\Catalog\AccessControlPermissionContributor;
use FlexCrm\Modules\Access\Infrastructure\Catalog\WireInfrastructurePermissionContributor;
use FlexCrm\Modules\Access\Infrastructure\Persistence\PgRolePresetLineageRepository;
use Illuminate\Database\Connection;
use Illuminate\Database\Seeder;
use RuntimeException;
use stdClass;

/**
 * Seeds the 5 neutral `SystemRoleArchetype` presets via the AOT permission catalog
 * and {@see TenantPermissionCatalogSynchronizer} (`ADR-N17`).
 */
final class SystemRoleCatalogSeeder extends Seeder
{
    public function __construct(
        private readonly Connection $database,
        private readonly ?CompiledPermissionCatalog $compiledCatalog = null,
    ) {}

    public function run(): void
    {
        $db = $this->database;
        if ($db->transactionLevel() !== 0 || $db->getPdo()->inTransaction()) {
            throw new RuntimeException('System role seeding must own its transaction.');
        }

        $catalog = $this->compiledCatalog ?? self::defaultCatalog();
        $synchronizer = new TenantPermissionCatalogSynchronizer(new PgRolePresetLineageRepository($db));

        $db->transaction(function () use ($db, $catalog, $synchronizer): void {
            $accountId = $this->initializeSeedContext($db);
            $_ = $synchronizer->sync($accountId, $catalog, ['plan:base']);
        });
    }

    public static function defaultCatalog(): CompiledPermissionCatalog
    {
        return (new PermissionCatalogCompilationPass())->compile(
            [
                new AccessControlPermissionContributor(),
                new WireInfrastructurePermissionContributor(),
            ],
            [
                'Access' => ['access', 'wire', 'webhooks'],
            ],
        );
    }

    /** Shared PG19 and tenant guard for direct seed transactions. */
    public static function guardSeedContext(Connection $db): void
    {
        $db->unprepared("SET LOCAL lock_timeout = '2s'; SET LOCAL statement_timeout = '60s';");
        if ($db->scalar(<<<'SQL'
            SELECT pg_catalog.current_database() = ?
                AND current_user IN ('crm_core_maintenance', 'crm_core_migrator')
                AND pg_catalog.current_setting('server_version_num')::int / 10000 = 19
            SQL, [$db->getDatabaseName()], false) !== true || $db->scalar(<<<'SQL'
            SELECT EXISTS (
                SELECT FROM public.tenant_binding AS b WHERE b.singleton
                  AND b.owner_id = 'tenant-postgres' AND b.protocol IN ('tenant.binding/1', 'tenant-postgres/v1')
                  AND b.resource_ref <> '' AND b.incarnation <> '' AND b.recovery_generation <> ''
                  AND pg_catalog.to_jsonb(b) @> ?::jsonb
            )
            SQL, [json_encode($db->getConfig('tenant_binding') ?? new stdClass(), JSON_THROW_ON_ERROR)], false) !== true) {
            throw new RuntimeException('System role seeding requires the configured tenant database and seed role.');
        }

        $db->selectOne(<<<'SQL'
            SELECT pg_catalog.set_config('flexcrm.company_mode', 'system', true),
                   pg_catalog.set_config('flexcrm.allow_system_seed', 'on', true)
            SQL, [], false);
    }

    private function initializeSeedContext(Connection $db): string
    {
        self::guardSeedContext($db);

        $accountId = $db->scalar(
            "SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')",
            [],
            false,
        );

        if (!is_string($accountId) || $accountId === '') {
            $accountId = $db->scalar(
                'SELECT account_id::text FROM org.org_entitlement_cache WHERE id = 1',
                [],
                false,
            );
        }

        return is_string($accountId) && $accountId !== ''
            ? $accountId
            : '00000000-0000-7000-8000-000000000000';
    }
}
