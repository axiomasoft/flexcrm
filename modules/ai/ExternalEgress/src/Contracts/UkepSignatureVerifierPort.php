<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Contracts;

interface UkepSignatureVerifierPort
{
    /** Verify the detached signature against the exact package bytes and return the signer's SHA-256 certificate thumbprint. */
    public function verify(string $payload, string $signature, string $expectedSha256): string;
}
