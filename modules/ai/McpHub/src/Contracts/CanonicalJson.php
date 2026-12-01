<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Contracts;

interface CanonicalJson
{
    public function canonicalize(string $json, bool $zeroFloat = false): string;
}
