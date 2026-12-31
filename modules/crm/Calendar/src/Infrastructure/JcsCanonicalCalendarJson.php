<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Infrastructure;

use FlexCMS\Kernel\Json\JcsCanonicalizer;
use FlexCMS\Kernel\Json\JcsDigest;
use FlexCrm\Modules\Calendar\Contracts\CanonicalCalendarJson;

final readonly class JcsCanonicalCalendarJson implements CanonicalCalendarJson
{
    public function __construct(private JcsCanonicalizer $canonicalizer) {}

    public function digest(array $semantics): string
    {
        return JcsDigest::ofCanonical($this->canonicalizer->canonicalize(
            json_encode((object) $semantics, JSON_THROW_ON_ERROR),
            zeroFloat: true,
        ))->value;
    }
}
