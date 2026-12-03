<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Queries;

use FlexCrm\Modules\EntityDirectory\Application\Dto\EntityAccessRequestItemDto;

/**
 * `entities.resolve_access_batch` request body. Identity, active role and licensed slots are deliberately absent:
 * they are read from the signed `FlexCrm-Context` (OperationContext) only.
 */
final readonly class ResolveAccessBatchInput
{
    /**
     * @param string $purpose one of `discussion_bind | drive_bind | feed_attach | rag_citation | relation_link`
     * @param list<EntityAccessRequestItemDto> $items 1..100 entity references
     */
    public function __construct(
        public string $purpose,
        public array $items,
    ) {}
}
