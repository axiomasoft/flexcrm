<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Queries;

use FlexCrm\Modules\EntityDirectory\Application\Dto\EntityRefDto;

/**
 * `entities.get_summary_batch` request body.
 */
final readonly class GetSummaryBatchInput
{
    /**
     * @param list<EntityRefDto> $items 1..100 entity references
     */
    public function __construct(
        public array $items,
    ) {}
}
