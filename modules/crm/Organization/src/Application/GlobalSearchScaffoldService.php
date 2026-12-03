<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application;

use FlexCrm\Modules\Organization\Application\Actions\SearchOrgAction;
use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\Organization\Contracts\Search\GlobalSearchProviderInterface;

final readonly class GlobalSearchScaffoldService
{
    public function __construct(private SearchOrgAction $action) {}

    /** @return array<string, GlobalSearchProviderInterface> */
    public function providers(): array
    {
        return $this->action->providers();
    }

    /**
     * @param  array<string, GlobalSearchProviderInterface>  $providers
     * @param  array{string, string, bool}|null  $cursor
     * @return list<array<string, string>>
     */
    public function search(
        OrgActorContext $actor,
        string $query,
        string $field,
        array $providers,
        ?array $cursor,
        int $limit,
    ): array {
        return $this->action->execute($actor, $query, $field, $providers, $cursor, $limit);
    }
}
