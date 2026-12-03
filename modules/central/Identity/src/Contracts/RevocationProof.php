<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Contracts;

interface RevocationProof
{
    /** @param array<string, int> $epochs */
    public function verify(array $epochs): void;
}
