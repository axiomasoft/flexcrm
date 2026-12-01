<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Contracts;

interface AuditSigner
{
    /** @return array{signing_key_id: string, ed25519_signature: string} Signature encoded as lowercase hex. */
    public function sign(string $payload): array;

    public function verify(string $keyId, string $payload, string $signature): bool;
}
