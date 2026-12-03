<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Dtos;

final readonly class TaskTemplateIntraDependencyInput
{
    public function __construct(
        public string $predecessorNodeKey,
        public string $dependencyType = 'FS',
        public int $lagMinutes = 0,
    ) {}
}
