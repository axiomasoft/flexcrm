<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Contracts;

interface SigningKeys
{
    /** @return array{kid: string, key: string} */
    public function signingKey(): array;

    public function publicKey(string $kid): ?string;
}
