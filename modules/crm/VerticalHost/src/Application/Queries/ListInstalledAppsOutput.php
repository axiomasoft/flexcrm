<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Queries;

final readonly class ListInstalledAppsOutput
{
    /**
     * @param list<array<string, mixed>> $apps
     */
    public function __construct(
        public array $apps,
        public int $totalCount,
    ) {}
}
