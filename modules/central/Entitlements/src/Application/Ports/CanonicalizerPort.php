<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Ports;

interface CanonicalizerPort
{
    public function canonicalize(string $json, bool $zeroFloat = false): string;
}
