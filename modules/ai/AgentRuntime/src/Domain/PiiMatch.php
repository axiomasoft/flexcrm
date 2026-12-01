<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Domain;

final readonly class PiiMatch
{
    public function __construct(
        public int $offset,
        public int $length,
        public string $category,
        #[\SensitiveParameter] public string $canonical,
        public ?string $case = null,
    ) {}
}
