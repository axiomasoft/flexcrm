<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Queries;

use FlexCrm\Modules\EntityDirectory\Application\Dto\EntitySummaryResultDto;

/**
 * Canonical `entities.get_summary_batch` wire response projected by `Presentation\Projection\EntitySummaryProjector`
 * (full card / RedactedEntityBadge / hidden).
 */
final readonly class GetSummaryBatchOutput
{
    /**
     * @param list<EntitySummaryResultDto> $results
     */
    public function __construct(
        public array $results,
    ) {}

    /**
     * @return array{results: list<array{type: string, id: string, kind: string, visible: bool, summary: ?array<string, string|int|bool|null>}>}
     */
    #[\NoDiscard]
    public function toArray(): array
    {
        return [
            'results' => array_map(
                static fn (EntitySummaryResultDto $item): array => $item->toArray(),
                $this->results,
            ),
        ];
    }
}
