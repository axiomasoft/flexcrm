<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Application\Actions;

use FlexCrm\Modules\Provisioning\Application\Ports\TemplateCatalogRepositoryPort;
use FlexCrm\Modules\Provisioning\Application\Ports\TemplateDbaPort;
use FlexCrm\Modules\Provisioning\Application\Services\TemplateHygienePolicy;
use FlexCrm\Modules\Provisioning\Domain\FleetMigrationWave;
use RuntimeException;
use Throwable;

final readonly class BuildGoldenTemplateAction
{
    public function __construct(
        private TemplateCatalogRepositoryPort $catalog,
        private TemplateDbaPort $dba,
        private TemplateHygienePolicy $policy = new TemplateHygienePolicy(),
    ) {}

    /**
     * @param  list<array<string, mixed>>  $orderedMigrations
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function __invoke(
        object $dbaConnection,
        object $controlConnection,
        callable $dbConnector,
        int $version,
        array $orderedMigrations = [],
        array $options = [],
    ): array {
        return $this->execute($dbaConnection, $controlConnection, $dbConnector, $version, $orderedMigrations, $options);
    }

    /**
     * @param  list<array<string, mixed>>  $orderedMigrations
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function execute(
        object $dbaConnection,
        object $controlConnection,
        callable $dbConnector,
        int $version,
        array $orderedMigrations = [],
        array $options = [],
    ): array {
        $this->policy->assertVersion($version);
        $this->catalog->assertOutsideTransaction($controlConnection, $dbaConnection);
        $this->policy->assertS21Compliance(
            (bool) ($options['auto_load_migrations'] ?? false),
            $options['migrator_paths'] ?? [],
            $orderedMigrations,
        );
        $this->dba->assertDbaSession($dbaConnection);

        $targetDb = $this->dba->resolveTemplateDbName($version, $options['template_db_name'] ?? null);
        $stagingDb = $targetDb.'_build';
        $this->policy->assertStagingNameFits($stagingDb);
        $this->policy->assertOrderedMigrationsPresent($orderedMigrations);
        $this->catalog->assertSameCluster($controlConnection, $dbaConnection);

        $template = $this->catalog->loadTemplate($controlConnection, $version);
        if ($template !== null && ($template['status'] !== 'building' || $template['db_name'] !== $targetDb)) {
            throw new RuntimeException("Template version {$version} is already registered.");
        }

        $physical = $this->dba->physicalTemplate($dbaConnection, $targetDb);
        $templateId = $template['id'] ?? $options['template_id'] ?? FleetMigrationWave::generateUuidV7();

        if ($physical === null) {
            $staging = $this->dba->physicalTemplate($dbaConnection, $stagingDb);
            $canRename = $template !== null && $staging !== null && $this->dba->matchesPhysical($staging, $template, $version);
            if (!$canRename) {
                if ($staging !== null || $template !== null) {
                    throw new RuntimeException("Unverified or in-progress staging database {$stagingDb}.");
                }
                $marker = [
                    'protocol' => 'tenant-postgres/v1',
                    'owner_id' => 'tenant-postgres',
                    'resource_ref' => 'template:v'.$version,
                    'incarnation' => $options['incarnation'] ?? FleetMigrationWave::generateUuidV7(),
                    'recovery_generation' => $options['recovery_generation'] ?? bin2hex(random_bytes(16)),
                ];
                $this->policy->assertHex32($marker['recovery_generation']);

                try {
                    $schemaHash = $this->dba->buildStagingDatabase(
                        $dbaConnection, $dbConnector, $templateId, $version, $targetDb, $stagingDb, $marker, $orderedMigrations, $options,
                    );
                    $template = $this->catalog->insertBuildingTemplate($controlConnection, $templateId, $version, $targetDb, $schemaHash);
                } catch (Throwable $failure) {
                    // Only this invocation created staging. Preserve it once publication intent is recorded.
                    if ($this->catalog->loadTemplate($controlConnection, $version) === null
                        && $this->dba->physicalTemplate($dbaConnection, $stagingDb) !== null) {
                        $this->dba->dropDatabase($dbaConnection, $stagingDb);
                    }
                    throw $failure;
                }
            }

            $this->dba->promoteStagingToLive($dbaConnection, $stagingDb, $targetDb);
            $physical = $this->dba->physicalTemplate($dbaConnection, $targetDb);
        }

        if ($physical === null || $template === null || !$this->dba->matchesPhysical($physical, $template, $version)) {
            throw new RuntimeException("Database {$targetDb} has no matching publication intent.");
        }

        $schemaHash = $template['schema_hash'];
        $marker = $physical['identity']['marker'];
        $live = $this->dba->verifyLiveTemplate($dbaConnection, $dbConnector, $targetDb, $schemaHash, $marker, $options);
        $this->catalog->registerReadyTemplate($controlConnection, $dbaConnection, $template, $version);

        $manifest = $this->dba->buildManifest([
            'template_id' => $templateId,
            'template_version' => $version,
            'db_name' => $targetDb,
            'canonical_schema_sha256' => $schemaHash,
            'schema_digest' => $live['schema_digest'],
        ], $options['signing_key'] ?? null);

        return [
            'template_id' => $templateId,
            'version' => $version,
            'db_name' => $targetDb,
            'staging_db_name' => $stagingDb,
            'schema_hash' => $schemaHash,
            'schema_digest' => $live['schema_digest'],
            'schema_digest_binary' => $live['schema_digest_binary'],
            'marker' => $marker,
            'manifest' => $manifest,
            'verification' => $live['verification'],
        ];
    }
}
