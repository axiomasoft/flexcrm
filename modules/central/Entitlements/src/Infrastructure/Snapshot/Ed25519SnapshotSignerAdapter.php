<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Snapshot;

use Closure;
use FlexChassis\Runtime\FileSecrets;
use FlexCrm\Modules\Entitlements\Application\Ports\SnapshotSignerPort;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotPolicy;
use Illuminate\Contracts\Config\Repository;

final readonly class Ed25519SnapshotSignerAdapter implements SnapshotSignerPort
{
    public function __construct(
        private Ed25519SnapshotSigner $signer,
        private Repository $config,
    ) {}

    public function prepareFromConfig(string $keyId, string $publicKeyHex): Closure
    {
        $dir = (string) $this->config->get('tariffler.snapshot_signer.keys_dir', '/run/secrets/central/tariffler-ed25519');

        return $this->signer->prepare(new FileSecrets($dir), $keyId, $publicKeyHex);
    }

    public function policyDigest(SnapshotPolicy $policy): string
    {
        return $this->signer->policyDigest($policy);
    }
}
