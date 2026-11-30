<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Contracts;

use stdClass;

interface SignedSnapshotVerifierInterface
{
    public function verifyEnvelope(string $accountId, string $envelope): stdClass;

    public function verify(string $accountId, string $payload, string $signatureHex, ?string $keyId = null): stdClass;
}
