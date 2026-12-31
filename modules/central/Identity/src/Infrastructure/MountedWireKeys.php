<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Infrastructure;

use FlexCMS\Runtime\FileSecrets;
use FlexCMS\Runtime\Wire\MountedWireKeys as RuntimeMountedWireKeys;
use FlexCMS\Wire\Signing\KeyRingInterface;
use FlexCMS\Wire\Signing\WireKey;

final readonly class MountedWireKeys implements KeyRingInterface
{
    private RuntimeMountedWireKeys $inner;

    public function __construct(FileSecrets $files)
    {
        $this->inner = new RuntimeMountedWireKeys($files);
    }

    public function signingKey(string $issuerCell): WireKey
    {
        return $this->inner->signingKey($issuerCell);
    }

    public function verificationKey(string $issuerCell, string $kid): ?WireKey
    {
        return $this->inner->verificationKey($issuerCell, $kid);
    }
}
