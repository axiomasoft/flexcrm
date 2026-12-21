<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Dtos;

final readonly class EvaluateSegmentInput
{
    public function __construct(
        public string $segmentId,
        public int $version,
        public string $channel,
        public string $purpose,
        public string $listId,
        public ?string $cursor = null,
        public int $limit = 100,
    ) {}
}
