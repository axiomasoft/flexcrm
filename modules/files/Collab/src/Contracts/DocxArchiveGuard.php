<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Contracts;

interface DocxArchiveGuard
{
    public function assertSafe(string $bytes): void;
}
