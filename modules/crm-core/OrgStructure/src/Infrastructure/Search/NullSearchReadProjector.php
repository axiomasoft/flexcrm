<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Infrastructure\Search;

use FlexCrm\Modules\OrgStructure\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\OrgStructure\Contracts\Search\SearchReadProjectorPort;

final class NullSearchReadProjector implements SearchReadProjectorPort
{
    private const array DISPLAY_FIELDS = ['id', 'type', 'display_name', 'company_name', 'department_name'];

    public function allowsQueryField(string $field): bool
    {
        return $field === 'display_name';
    }

    public function projectRead(OrgActorContext $actor, array $candidate): ?array
    {
        $display = [];
        foreach (self::DISPLAY_FIELDS as $field) {
            if (is_string($candidate[$field] ?? null)) {
                $display[$field] = $candidate[$field];
            }
        }

        return isset($display['id'], $display['type'], $display['display_name']) ? $display : null;
    }
}
