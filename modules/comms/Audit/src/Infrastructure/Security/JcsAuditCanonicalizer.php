<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Security;

use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Audit\Contracts\AuditJsonCanonicalizer;

final readonly class JcsAuditCanonicalizer implements AuditJsonCanonicalizer
{
    public function __construct(private JcsCanonicalizer $jcs) {}

    public function canonicalize(string $json): string
    {
        return $this->jcs->canonicalize($json, zeroFloat: true);
    }
}
