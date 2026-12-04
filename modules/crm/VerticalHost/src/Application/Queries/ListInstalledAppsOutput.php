<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Queries;

final readonly class ListInstalledAppsOutput
{
    /**
     * @param list<array{
     *   id: string,
     *   app_code: string,
     *   slug: string,
     *   delivery_tier: string,
     *   trust_tier: string,
     *   tariff_slot: string,
     *   companion_external_slot: string|null,
     *   lifecycle_state: string,
     *   installed_version: string,
     *   seed_checksum_sha256: string
     * }> $apps
     */
    public function __construct(
        public array $apps,
        public int $totalCount,
    ) {}
}
