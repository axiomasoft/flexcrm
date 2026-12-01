<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Domain;

final readonly class MeteringResult
{
    /** @param array<string, mixed> $data */
    public function __construct(public array $data, public bool $replayed = false) {}
}
