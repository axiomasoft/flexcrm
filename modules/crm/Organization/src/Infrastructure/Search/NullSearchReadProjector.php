<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Infrastructure\Search;

use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\Organization\Contracts\Search\SearchReadProjectorPort;

final class NullSearchReadProjector implements SearchReadProjectorPort
{
    private const array DISPLAY_FIELDS = ['id', 'type', 'display_name', 'company_name', 'department_name'];

    public function allowsQueryField(string $field, array $nameFields): bool
    {
        return $field === 'display_name';
    }

    public function beginRead(OrgActorContext $actor): void {}

    public function fullTextColumn(string $type): string
    {
        return $type === 'user' ? 'search_vector_pii' : 'search_vector_public';
    }

    public function projectRead(OrgActorContext $actor, array $candidate, string $nameField): ?array
    {
        $candidate['display_name'] = $candidate[$nameField] ?? null;
        $display = [];
        foreach (self::DISPLAY_FIELDS as $field) {
            if (is_string($candidate[$field] ?? null)) {
                $display[$field] = $candidate[$field];
            }
        }

        return isset($display['id'], $display['type'], $display['display_name']) ? $display : null;
    }
}
