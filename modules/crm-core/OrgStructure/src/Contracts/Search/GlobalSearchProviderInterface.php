<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Contracts\Search;

interface GlobalSearchProviderInterface
{
    public const string SLOT = 'flexcrm.search.providers';

    /** @return list<string> */
    public function types(): array;

    public function displayNameField(string $type): string;

    /**
     * Called only inside the bound tenant transaction. Return the selected type in UUID order.
     *
     * @return list<array<string, string>> Rows contain id, type, and the original display name field.
     */
    public function find(string $type, string $query, ?string $boundaryId, bool $descending, int $limit, string $fullTextColumn): array;
}
