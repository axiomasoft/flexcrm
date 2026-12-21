<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Queries;

use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\EvaluateSegmentRepository;

final readonly class ReadSegmentQuery
{
    public function __construct(private EvaluateSegmentRepository $repository) {}

    /**
     * @return array<string, mixed>
     */
    public function execute(string $segmentId, ?int $version = null): array
    {
        $segment = $this->repository->readSegment($segmentId, $version);
        if ($segment === null) {
            throw SalesProblems::fromCode('segment_not_found', 404, 'Segment or requested version not found.');
        }

        return $segment;
    }
}
