<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Dto;


final readonly class UpdateQuietHoursOutput
{
    public function __construct(
        public string $category,
        public string $digestMode,
        public bool $quietHoursConfigured,
    ) {}
}
