<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Actions;

final readonly class InstallAppInput
{
    public function __construct(
        public string $slug,
        public ?string $expectedVersion = null,
    ) {}
}
