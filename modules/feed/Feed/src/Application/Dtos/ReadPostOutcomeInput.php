<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Dtos;

final readonly class ReadPostOutcomeInput
{
    public function __construct(
        public string $postId,
        public ?string $cursor = null,
        public int $limit = 20,
    ) {}
}
