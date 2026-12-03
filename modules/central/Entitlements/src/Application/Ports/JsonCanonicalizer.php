<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Ports;

interface JsonCanonicalizer
{
    public function canonicalize(string $json, bool $zeroFloat = false): string;
}
