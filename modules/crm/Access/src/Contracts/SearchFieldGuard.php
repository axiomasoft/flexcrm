<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Contracts;

interface SearchFieldGuard
{
    public function assertField(ResolvedFieldPolicy $policy, string $field): void;

    public function invalidField(): never;
}
