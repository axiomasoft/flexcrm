<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\SavedView;

final readonly class SavedViewQuery
{
    /** @param list<int|string> $bindings */
    public function __construct(
        public string $sql,
        public array $bindings,
        public string $phase,
        public ?SavedViewCursor $nextPhase,
    ) {}
}
