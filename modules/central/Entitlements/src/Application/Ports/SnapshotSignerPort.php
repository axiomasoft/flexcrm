<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Ports;

use Closure;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SignedSnapshot;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotPolicy;

interface SnapshotSignerPort
{
    /**
     * Load one atomic keyring before Tx1. The database supplies the active key ID and public key.
     *
     * @return Closure(string, int, \DateTimeImmutable, SnapshotPolicy): SignedSnapshot
     */
    public function prepareFromConfig(string $keyId, string $publicKeyHex): Closure;

    public function policyDigest(SnapshotPolicy $policy): string;
}
