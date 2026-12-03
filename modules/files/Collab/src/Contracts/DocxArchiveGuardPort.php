<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Contracts;

interface DocxArchiveGuardPort
{
    public function assertSafe(string $bytes): void;
}
