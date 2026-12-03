<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Infrastructure\Repositories;

use FlexCrm\Modules\Organization\Application\Ports\SearchExtensionRegistry;
use FlexCrm\Modules\Organization\Contracts\Search\GlobalSearchProvider;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgConnectionResolver;
use Packman\Plugins\Contracts\Contributions\Extensions;

final readonly class PgSearchRegistry implements SearchExtensionRegistry
{
    public function __construct(private PgConnectionResolver $connections, private Extensions $extensions) {}

    public function providers(): array
    {
        return $this->extensions->resolve(GlobalSearchProvider::class);
    }

    public function snippet(string $display, string $query): string
    {
        return (string) $this->connections->connection()->scalar(
            "SELECT pg_catalog.ts_headline('pg_catalog.simple', ?,
                pg_catalog.plainto_tsquery('pg_catalog.simple', ?),
                'StartSel=[, StopSel=], MaxWords=12, MinWords=1')",
            [$display, $query],
            false,
        );
    }
}
