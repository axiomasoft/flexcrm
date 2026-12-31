<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Wire;

use FlexCMS\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Modules\Entitlements\Application\Ports\JsonCanonicalizer;

final readonly class JcsCanonicalizerAdapter implements JsonCanonicalizer
{
    public function __construct(private JcsCanonicalizer $jcs) {}

    public function canonicalize(string $json, bool $zeroFloat = false): string
    {
        return $this->jcs->canonicalize($json, $zeroFloat);
    }
}
