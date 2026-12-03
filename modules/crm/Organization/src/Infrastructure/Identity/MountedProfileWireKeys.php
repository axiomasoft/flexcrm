<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Infrastructure\Identity;

use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Wire\Signing\KeyRingInterface;
use FlexChassis\Wire\Signing\WireKey;
use JsonException;
use RuntimeException;

final readonly class MountedProfileWireKeys implements KeyRingInterface
{
    public function __construct(private FileSecrets $files) {}

    public function signingKey(string $issuerCell): WireKey
    {
        ['kid' => $kid, 'key' => $key] = $this->files->key($issuerCell.'.json', 32);

        return new WireKey($kid, $key);
    }

    public function verificationKey(string $issuerCell, string $kid): ?WireKey
    {
        try {
            ['key' => $key] = $this->files->key($issuerCell.'.json', 32, $kid);

            return new WireKey($kid, $key);
        } catch (RuntimeException|JsonException) {
            return null;
        }
    }
}
