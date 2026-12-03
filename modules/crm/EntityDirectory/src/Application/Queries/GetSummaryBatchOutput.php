<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Queries;

use FlexCrm\Sdk\Entity\EntityRef;
use FlexCrm\Sdk\Entity\EntitySummaryItem;

/**
 * Raw summary batch result; the wire shape (full card / RedactedEntityBadge / hidden) is produced by
 * `Presentation\Projection\EntitySummaryProjector`.
 */
final readonly class GetSummaryBatchOutput
{
    /**
     * @param list<array{ref: EntityRef, visible: bool, summary: ?EntitySummaryItem}> $items
     */
    public function __construct(
        public array $items,
    ) {}
}
