<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Contracts;

interface TusPartStorage
{
    public function write(TusPart $part, string $bytes): void;

    public function read(TusPart $part): string;
}
