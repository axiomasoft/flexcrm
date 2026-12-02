<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Dto;


final readonly class UpdateQuietHoursInput
{
    public function __construct(
        public string $category,
        public string $digestMode,
        public string $timezone = 'UTC',
        public ?int $startMinute = null,
        public ?int $endMinute = null,
    ) {}
}
