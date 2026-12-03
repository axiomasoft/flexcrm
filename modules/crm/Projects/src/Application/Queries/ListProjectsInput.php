<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Queries;

use FlexCrm\Sdk\Attributes\FromQuery;

final readonly class ListProjectsInput
{
    public function __construct(
        #[FromQuery('status')]
        public ?string $status = null,
        #[FromQuery('kind')]
        public ?string $kind = null,
        #[FromQuery('limit')]
        public int $limit = 20,
        #[FromQuery('afterId')]
        public ?string $afterId = null,
    ) {}
}
