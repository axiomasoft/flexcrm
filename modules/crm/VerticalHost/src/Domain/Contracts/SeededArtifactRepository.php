<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Domain\Contracts;

use FlexCrm\Modules\VerticalHost\Domain\Entities\SeededArtifact;

interface SeededArtifactRepository
{
    /**
     * @return array<string, SeededArtifact> Keyed by `<artifact_kind>:<artifact_key>`
     */
    #[\NoDiscard]
    public function listByInstalledApp(string $accountId, string $installedAppId): array;

    public function upsert(SeededArtifact $artifact): void;
}
