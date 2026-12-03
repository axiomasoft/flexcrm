<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Ports;

use FlexCrm\Modules\Organization\Contracts\Search\GlobalSearchProviderInterface;

interface SearchExtensionRegistryPort
{
    /**
     * @return list<GlobalSearchProviderInterface>
     */
    public function providers(): array;

    public function snippet(string $display, string $query): string;
}
