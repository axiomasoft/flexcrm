<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Queries;

/**
 * `entities.exists_batch` request body (system integrity reconciliation / 152-FZ erasure orchestration only).
 */
final readonly class ExistsBatchInput
{
    /**
     * @param list<array{type: string, id: string}> $items 1..100 entity references
     */
    public function __construct(
        public array $items,
    ) {}
}
