<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Dtos;

final readonly class TransitionTaskInput
{
    public function __construct(
        public string $id,
        public ?int $version = null,
        public ?string $rejectReason = null,
    ) {}
}
