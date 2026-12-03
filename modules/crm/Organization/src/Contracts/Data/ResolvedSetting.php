<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Contracts\Data;

final readonly class ResolvedSetting
{
    public function __construct(
        public string $key,
        public mixed $value,
        public string $resolvedFromScope,
        public bool $isSensitive,
    ) {}
}
