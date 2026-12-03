<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Queries;

use FlexCrm\Sdk\Attributes\FromRoute;

/**
 * `entities.relations.list` request (dual-end ACL: the anchor and every opposite end must be visible).
 */
final readonly class ListEntityRelationsInput
{
    public function __construct(
        #[FromRoute]
        public string $entityType,
        #[FromRoute]
        public string $entityId,
        public string $direction = 'both',
        public int $limit = 50,
        public ?string $afterId = null,
    ) {}
}
