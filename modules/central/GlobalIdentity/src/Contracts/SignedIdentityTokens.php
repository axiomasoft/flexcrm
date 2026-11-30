<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Contracts;

interface SignedIdentityTokens
{
    /** Load mounted keys before opening a SQL transaction. */
    public function prepare(): array;

    /** Include the issuer and generate a unique token ID when the caller has supplied none. */
    public function seal(array $key, string $type, array $claims): string;

    /** Verify the issuer, token type, and signature before returning claims. */
    public function open(string $token, string $type): array;
}
