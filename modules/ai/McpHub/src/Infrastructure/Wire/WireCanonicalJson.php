<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Infrastructure\Wire;

use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\McpHub\Contracts\CanonicalJson;

final readonly class WireCanonicalJson implements CanonicalJson
{
    public function __construct(private JcsCanonicalizer $canonicalizer) {}

    public function canonicalize(string $json, bool $zeroFloat = false): string
    {
        return $this->canonicalizer->canonicalize($json, $zeroFloat);
    }
}
