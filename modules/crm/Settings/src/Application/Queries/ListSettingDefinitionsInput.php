<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Application\Queries;

use FlexCrm\Sdk\Attributes\FromQuery;

final readonly class ListSettingDefinitionsInput
{
    public function __construct(
        #[FromQuery]
        public int $limit = 50,
        #[FromQuery]
        public ?string $cursor = null,
        #[FromQuery]
        public ?string $modulePrefix = null,
    ) {}
}
