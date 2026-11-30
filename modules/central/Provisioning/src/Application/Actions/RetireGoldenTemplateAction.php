<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Application\Actions;

use DateTimeImmutable;
use FlexCrm\Modules\Provisioning\Application\Ports\TemplateCatalogRepositoryPort;
use FlexCrm\Modules\Provisioning\Application\Ports\TemplateDbaPort;

final readonly class RetireGoldenTemplateAction
{
    public function __construct(
        private TemplateCatalogRepositoryPort $catalog,
        private TemplateDbaPort $dba,
    ) {}

    public function __invoke(
        object $controlConnection,
        object $dbaConnection,
        int $version,
        DateTimeImmutable $retiredAt,
        ?DateTimeImmutable $now = null,
    ): bool {
        return $this->execute($controlConnection, $dbaConnection, $version, $retiredAt, $now);
    }

    public function execute(
        object $controlConnection,
        object $dbaConnection,
        int $version,
        DateTimeImmutable $retiredAt,
        ?DateTimeImmutable $now = null,
    ): bool {
        $this->catalog->assertOutsideTransaction($controlConnection, $dbaConnection);
        $this->dba->assertDbaSession($dbaConnection);
        $this->catalog->assertSameCluster($controlConnection, $dbaConnection);

        // Retention is measured using the cluster clock and the timestamp stored at publication.
        $decision = $this->catalog->beginTemplateRetirement($controlConnection, $version);
        if ($decision['action'] === 'skip') {
            return false;
        }
        if ($decision['action'] === 'already_dropped') {
            return true;
        }

        $template = $decision['template'];
        $dbName = $decision['db_name'];
        $physical = $this->dba->physicalTemplate($dbaConnection, $dbName);
        if ($physical === null || !$this->dba->matchesPhysical($physical, $template, $version) || !$physical['past_retention']) {
            return false;
        }

        $this->dba->dropRetiredTemplate($dbaConnection, $dbName);
        $this->catalog->markTemplateDropped($controlConnection, $template['id']);

        return true;
    }
}
