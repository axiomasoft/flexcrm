<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Application\Ports;

use FlexCrm\Modules\OrgStructure\Contracts\Search\GlobalSearchProviderInterface;

interface SearchExtensionRegistryPort
{
    /**
     * @return list<GlobalSearchProviderInterface>
     */
    public function providers(): array;

    public function snippet(string $display, string $query): string;
}
