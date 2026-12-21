<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Queries;

use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\EvaluateSegmentRepository;

final readonly class ListSegmentsQuery
{
    public function __construct(private EvaluateSegmentRepository $repository) {}

    /**
     * @return array{items: list<array<string, mixed>>, nextCursor: ?string}
     */
    public function execute(?string $cursor = null, int $limit = 50): array
    {
        return $this->repository->listSegments($cursor, $limit);
    }
}
