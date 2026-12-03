<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Contracts\Search;

use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;

interface SearchReadProjectorPort
{
    /** @param array<string, string> $nameFields Provider-owned display name source field by type. */
    public function allowsQueryField(string $field, array $nameFields): bool;

    public function beginRead(OrgActorContext $actor): void;

    public function fullTextColumn(string $type): string;

    /** @return array<string, string>|null */
    public function projectRead(OrgActorContext $actor, array $candidate, string $nameField): ?array;
}
