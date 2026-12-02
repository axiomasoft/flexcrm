<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Dto;


final readonly class CreateFeedGroupInput
{
    public function __construct(
        public string $name,
        public ?string $description = null,
    ) {}
}
