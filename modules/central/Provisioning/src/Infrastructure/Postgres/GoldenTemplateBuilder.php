<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Postgres;

use DateTimeImmutable;
use FlexCrm\Modules\Provisioning\Application\Actions\BuildGoldenTemplateAction;
use FlexCrm\Modules\Provisioning\Application\Actions\RetireGoldenTemplateAction;
use FlexCrm\Modules\Provisioning\Application\Ports\TemplateCatalogRepositoryPort;
use FlexCrm\Modules\Provisioning\Application\Ports\TemplateDbaPort;
use FlexCrm\Modules\Provisioning\Application\Services\TemplateHygienePolicy;
use FlexCrm\Modules\Provisioning\Infrastructure\Repositories\PostgresTemplateCatalogRepository;
use PDO;

/**
 * Thin backward-compatible facade for immutable PG 19 Golden Template builds and retirements.
 */
final readonly class GoldenTemplateBuilder
{
    private BuildGoldenTemplateAction $buildAction;
    private RetireGoldenTemplateAction $retireAction;

    public function __construct(
        ClusterRoleBootstrapper $roles = new ClusterRoleBootstrapper(),
        SchemaDigestCalculator $digest = new SchemaDigestCalculator(),
        ?TemplateCatalogRepositoryPort $catalog = null,
        ?TemplateDbaPort $dba = null,
    ) {
        $policy = new TemplateHygienePolicy();
        $resolvedDba = $dba ?? new StagingTemplateProvisioner($roles, $digest, $policy, new TemplateManifestSigner($digest));
        $resolvedCatalog = $catalog ?? new PostgresTemplateCatalogRepository($resolvedDba);
        $this->buildAction = new BuildGoldenTemplateAction($resolvedCatalog, $resolvedDba, $policy);
        $this->retireAction = new RetireGoldenTemplateAction($resolvedCatalog, $resolvedDba);
    }

    /**
     * @param  callable(string, ?string): PDO  $dbConnector
     * @param  list<array<string, mixed>>  $orderedMigrations
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function build(
        PDO $dbaPdo,
        PDO $controlPdo,
        callable $dbConnector,
        int $version,
        array $orderedMigrations = [],
        array $options = [],
    ): array {
        return $this->buildAction->execute($dbaPdo, $controlPdo, $dbConnector, $version, $orderedMigrations, $options);
    }

    public function retireTemplate(
        PDO $controlPdo,
        PDO $dbaPdo,
        int $version,
        DateTimeImmutable $retiredAt,
        ?DateTimeImmutable $now = null,
    ): bool {
        return $this->retireAction->execute($controlPdo, $dbaPdo, $version, $retiredAt, $now);
    }
}
