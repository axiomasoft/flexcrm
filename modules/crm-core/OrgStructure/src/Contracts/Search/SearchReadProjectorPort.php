<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Contracts\Search;

use FlexCrm\Modules\OrgStructure\Contracts\Data\OrgActorContext;

interface SearchReadProjectorPort
{
    public function allowsQueryField(string $field): bool;

    /** @return array<string, string>|null */
    public function projectRead(OrgActorContext $actor, array $candidate): ?array;
}
