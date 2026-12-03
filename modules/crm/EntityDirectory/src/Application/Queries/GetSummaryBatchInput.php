<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Queries;

/**
 * `entities.get_summary_batch` request body.
 */
final readonly class GetSummaryBatchInput
{
    /**
     * @param list<array{type: string, id: string}> $items 1..100 entity references
     */
    public function __construct(
        public array $items,
    ) {}
}
