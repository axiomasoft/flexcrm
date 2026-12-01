<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Contracts;

interface AuditJsonCanonicalizer
{
    public function canonicalize(string $json): string;
}
