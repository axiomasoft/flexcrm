<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Postgres;

use FlexCrm\DbVerify\CatalogVerifier;
use FlexCrm\DbVerify\GrantsApplier;
use FlexCrm\Modules\Provisioning\Application\Ports\TemplateDba;
use FlexCrm\Modules\Provisioning\Application\Services\TemplateHygienePolicy;
use FlexCrm\Modules\Provisioning\Domain\ClusterRoleCatalog;
use FlexCrm\Modules\Provisioning\Contracts\ProvisionAccountCommand;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

final readonly class StagingTemplateProvisioner implements TemplateDba
{
    /** @var list<string> */
    private const array DEFAULT_EXTENSIONS = ['ltree', 'btree_gist', 'pg_trgm', 'vector'];

    private StagingTenantCatalogInitializer $initializer;

    public function __construct(
        private ClusterRoleBootstrapper $roles = new ClusterRoleBootstrapper(),
        private SchemaDigestCalculator $digest = new SchemaDigestCalculator(),
        private TemplateHygienePolicy $policy = new TemplateHygienePolicy(),
        private TemplateManifestSigner $signer = new TemplateManifestSigner(),
        ?StagingTenantCatalogInitializer $initializer = null,
    ) {
        $this->initializer = $initializer ?? new StagingTenantCatalogInitializer($roles, $policy);
    }

    public function assertDbaSession(object $dbaConnection): void
    {
        self::ensureDbVerifyLoaded();
        ClusterRoleBootstrapper::assertDbaSession(self::pdo($dbaConnection));
    }

    public function resolveTemplateDbName(int $version, ?string $override): string
    {
        self::ensureDbVerifyLoaded();
        $name = $override ?? "template_flexcrm_v{$version}";
        if (CatalogVerifier::templateBindingReference($name) !== 'template:v'.$version) {
            throw new InvalidArgumentException("Invalid golden template database name: {$name}");
        }

        return $name;
    }

    public function physicalTemplate(object $dbaConnection, string $database): ?array
    {
        $stmt = self::pdo($dbaConnection)->prepare(<<<'SQL'
            SELECT d.oid, d.datistemplate AS is_template, d.datallowconn AS allow_connections,
                   (SELECT substr(setting, length('flexcrm.template_identity=') + 1) FROM unnest(s.setconfig) setting
                     WHERE setting LIKE 'flexcrm.template_identity=%') AS identity,
                   COALESCE((SELECT substr(setting, length('flexcrm.template_retired_at=') + 1)::timestamptz <= clock_timestamp() - interval '24 hours'
                     FROM unnest(s.setconfig) setting WHERE setting LIKE 'flexcrm.template_retired_at=%'), false) AS past_retention
              FROM pg_catalog.pg_database d
              LEFT JOIN pg_catalog.pg_db_role_setting s ON s.setdatabase = d.oid AND s.setrole = 0
             WHERE d.datname = ?
            SQL);
        $stmt->execute([$database]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $row['identity'] = json_decode($row['identity'] ?? 'null', true, 512, JSON_THROW_ON_ERROR);

        return $row;
    }

    public function matchesPhysical(array $physical, array $template, int $version): bool
    {
        $identity = $physical['identity'];
        $marker = is_array($identity) ? ($identity['marker'] ?? null) : null;

        return is_array($identity) && is_array($marker)
            && ($identity['oid'] ?? null) === (string) $physical['oid']
            && ($identity['id'] ?? null) === $template['id']
            && ($identity['version'] ?? null) === $version
            && ($identity['target'] ?? null) === $template['db_name']
            && ($identity['schema_hash'] ?? null) === $template['schema_hash']
            && ((($marker['protocol'] ?? null) === 'tenant-postgres/v1' && ($marker['resource_ref'] ?? null) === 'template:v'.$version)
                || (($marker['protocol'] ?? null) === 'tenant.binding/1' && ($marker['resource_ref'] ?? null) === 'template:template_flexcrm_v'.$version))
            && ($marker['owner_id'] ?? null) === 'tenant-postgres'
            && is_string($marker['incarnation'] ?? null) && preg_match(ProvisionAccountCommand::UUID_V7, $marker['incarnation']) === 1
            && is_string($marker['recovery_generation'] ?? null)
            && preg_match('/\A[0-9a-f]{32}\z/', $marker['recovery_generation']) === 1;
    }

    public function buildStagingDatabase(
        object $dbaConnection,
        callable $dbConnector,
        string $templateId,
        int $version,
        string $targetDb,
        string $stagingDb,
        array $marker,
        array $orderedMigrations,
        array $options,
    ): string {
        self::ensureDbVerifyLoaded();
        $dbaPdo = self::pdo($dbaConnection);
        $qStaging = ClusterRoleCatalog::quoteIdent($stagingDb);
        $verify = $options['catalog_verifier'] ?? (new CatalogVerifier())->verify(...);

        $dbaPdo->exec("CREATE DATABASE {$qStaging} WITH TEMPLATE template0 ENCODING 'UTF8' LOCALE_PROVIDER 'builtin' BUILTIN_LOCALE 'PG_UNICODE_FAST' ALLOW_CONNECTIONS false");
        $dbaPdo->exec("REVOKE ALL ON DATABASE {$qStaging} FROM PUBLIC");
        $dbaPdo->exec("ALTER DATABASE {$qStaging} SET default_toast_compression = 'lz4'");
        $ownershipComment = $options['ownership_comment'] ?? null;
        if (is_string($ownershipComment) && $ownershipComment !== '') {
            $dbaPdo->exec("COMMENT ON DATABASE {$qStaging} IS ".$dbaPdo->quote($ownershipComment));
        }
        $dbaPdo->exec("ALTER DATABASE {$qStaging} ALLOW_CONNECTIONS true");

        $stagingPdo = $dbConnector($stagingDb, null);
        try {
            StagingTenantCatalogInitializer::assertConnectedTo($stagingPdo, $stagingDb);
            self::assertSameCluster($stagingPdo, $dbaPdo);
            $this->initializer->initialize($stagingPdo, $stagingDb, $options['extensions'] ?? self::DEFAULT_EXTENSIONS, $marker);
            if (($options['pre_install_definers'] ?? []) !== []) {
                $this->roles->bootstrapDefinerFunctions($stagingPdo, $options['definer_owners'] ?? [], $options['definer_execute_grants'] ?? [], $options['pre_install_definers']);
            }
            $this->initializer->runOrderedMigrations($stagingDb, $dbConnector, $orderedMigrations, $options['disconnect'] ?? null);
            $this->roles->bootstrapDefinerFunctions($stagingPdo, $options['definer_owners'] ?? [], $options['definer_execute_grants'] ?? []);
            (new GrantsApplier())->apply($stagingPdo, 'template');
            $this->policy->assertVerificationPassed($verify($stagingPdo, 'template', true));
            $schemaHash = $this->digest->calculateTenantPostgresCatalogHash($stagingPdo);
            $stagingPhysical = $this->physicalTemplate($dbaPdo, $stagingDb)
                ?? throw new RuntimeException("Missing staging physical catalog metadata for {$stagingDb}.");
            self::recordIdentity($dbaPdo, $stagingDb, $targetDb, (string) $stagingPhysical['oid'], $templateId, $version, $schemaHash, $marker);

            return $schemaHash;
        } finally {
            if ($stagingPdo->inTransaction()) {
                $stagingPdo->rollBack();
            }
            if (isset($options['disconnect'])) {
                ($options['disconnect'])($stagingPdo);
            }
            unset($stagingPdo);
        }
    }

    /** @param array<string, string> $marker */
    public static function recordIdentity(PDO $pdo, string $staging, string $target, string $oid, string $id, int $version, string $schemaHash, array $marker): void
    {
        $identity = ['id' => $id, 'version' => $version, 'target' => $target, 'oid' => $oid, 'schema_hash' => $schemaHash, 'marker' => $marker];
        $pdo->exec('ALTER DATABASE '.ClusterRoleCatalog::quoteIdent($staging).' SET flexcrm.template_identity = '.$pdo->quote(json_encode($identity, JSON_THROW_ON_ERROR)));
    }

    public function dropDatabase(object $dbaConnection, string $database): void
    {
        self::pdo($dbaConnection)->exec('DROP DATABASE '.ClusterRoleCatalog::quoteIdent($database));
    }

    public function promoteStagingToLive(object $dbaConnection, string $stagingDb, string $targetDb): void
    {
        $dbaPdo = self::pdo($dbaConnection);
        $qStaging = ClusterRoleCatalog::quoteIdent($stagingDb);
        $qTarget = ClusterRoleCatalog::quoteIdent($targetDb);
        $dbaPdo->beginTransaction();
        try {
            $dbaPdo->exec("ALTER DATABASE {$qStaging} RENAME TO {$qTarget}");
            $dbaPdo->exec("ALTER DATABASE {$qTarget} WITH IS_TEMPLATE true ALLOW_CONNECTIONS true");
            $dbaPdo->commit();
        } catch (Throwable $failure) {
            $dbaPdo->rollBack();
            throw $failure;
        }
    }

    public function verifyLiveTemplate(
        object $dbaConnection,
        callable $dbConnector,
        string $targetDb,
        string $expectedSchemaHash,
        array $expectedMarker,
        array $options,
    ): array {
        self::ensureDbVerifyLoaded();
        $dbaPdo = self::pdo($dbaConnection);
        $verify = $options['catalog_verifier'] ?? (new CatalogVerifier())->verify(...);
        $livePdo = $dbConnector($targetDb, null);
        try {
            StagingTenantCatalogInitializer::assertConnectedTo($livePdo, $targetDb);
            self::assertSameCluster($livePdo, $dbaPdo);
            $liveVerification = $verify($livePdo, 'template', false);
            $this->policy->assertVerificationPassed($liveVerification);
            $liveMarker = $livePdo->query('SELECT protocol, owner_id, resource_ref, incarnation, recovery_generation FROM public.tenant_binding')->fetch(PDO::FETCH_ASSOC);
            if ($liveMarker !== $expectedMarker || !hash_equals($expectedSchemaHash, $this->digest->calculateTenantPostgresCatalogHash($livePdo))) {
                throw new RuntimeException("Database {$targetDb} no longer matches its verified build.");
            }
            $schemaDigestHex = $this->digest->calculateHex($livePdo);
            $schemaDigestBinary = hex2bin($schemaDigestHex);
            if ($schemaDigestBinary === false) {
                throw new RuntimeException('Failed to decode computed schema_digest hex.');
            }

            return ['verification' => $liveVerification, 'schema_digest' => $schemaDigestHex, 'schema_digest_binary' => $schemaDigestBinary];
        } finally {
            if (isset($options['disconnect'])) {
                ($options['disconnect'])($livePdo);
            }
            unset($livePdo);
        }
    }

    public function dropRetiredTemplate(object $dbaConnection, string $dbName): void
    {
        $dbaPdo = self::pdo($dbaConnection);
        $qDb = ClusterRoleCatalog::quoteIdent($dbName);
        $dbaPdo->exec("ALTER DATABASE {$qDb} WITH IS_TEMPLATE false ALLOW_CONNECTIONS false");
        $dbaPdo->exec("DROP DATABASE {$qDb}");
    }

    public function buildManifest(array $payload, ?array $signingKey): array
    {
        return $this->signer->build($payload, $signingKey);
    }

    private static function ensureDbVerifyLoaded(): void
    {
        $root = dirname(__DIR__, 6);
        foreach ([CatalogVerifier::class => $root.'/tools/db-verify/src/CatalogVerifier.php', GrantsApplier::class => $root.'/tools/db-verify/src/GrantsApplier.php'] as $class => $file) {
            if (!class_exists($class) && is_file($file)) {
                require_once $file;
            }
        }
    }

    private static function assertSameCluster(PDO $a, PDO $b): void
    {
        if ($a !== $b && $a->query('SELECT system_identifier FROM pg_catalog.pg_control_system()')->fetchColumn() !== $b->query('SELECT system_identifier FROM pg_catalog.pg_control_system()')->fetchColumn()) {
            throw new RuntimeException('Template publication requires connections on the same PostgreSQL cluster.');
        }
    }

    private static function pdo(object $connection): PDO
    {
        if (!$connection instanceof PDO) {
            throw new InvalidArgumentException('StagingTemplateProvisioner requires a PDO connection.');
        }

        return $connection;
    }
}
