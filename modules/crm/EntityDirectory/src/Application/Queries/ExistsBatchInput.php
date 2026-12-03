<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Queries;

use FlexCrm\Modules\EntityDirectory\Application\Dto\EntityRefDto;

/**
 * `entities.exists_batch` request body (system integrity reconciliation / 152-FZ erasure orchestration only).
 */
final readonly class ExistsBatchInput
{
    /**
     * @param list<EntityRefDto> $items 1..100 entity references
     */
    public function __construct(
        public array $items,
    ) {}
}
