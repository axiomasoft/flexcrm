<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\SavedView;

final readonly class SavedViewCursor
{
    /** @param array<int, string|null> $values */
    public function __construct(public string $phase, public ?string $id = null, public array $values = []) {}
}
