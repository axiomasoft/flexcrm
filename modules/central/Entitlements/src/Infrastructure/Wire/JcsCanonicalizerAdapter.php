<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Wire;

use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Entitlements\Application\Ports\CanonicalizerPort;

final readonly class JcsCanonicalizerAdapter implements CanonicalizerPort
{
    public function __construct(private JcsCanonicalizer $jcs) {}

    public function canonicalize(string $json, bool $zeroFloat = false): string
    {
        return $this->jcs->canonicalize($json, $zeroFloat);
    }
}
