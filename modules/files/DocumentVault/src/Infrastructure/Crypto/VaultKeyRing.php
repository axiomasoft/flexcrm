<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Crypto;

use RuntimeException;

final class VaultKeyRing
{
    public static function load(string $directory, string $active): FlexCrmKeyManagementPort
    {
        $paths = glob(rtrim($directory, '/').'/*.key');
        if ($paths === false || $paths === []) {
            throw new RuntimeException('Vault KEKs must be mounted as UUID-named .key files.');
        }
        $keys = [];
        foreach ($paths as $path) {
            $contents = @file_get_contents($path, length: 129);
            $key = $contents === false ? false : base64_decode(trim($contents), true);
            if ($key === false || strlen($key) !== 32) {
                throw new RuntimeException('Invalid Vault KEK secret.');
            }
            $keys[basename($path, '.key')] = $key;
        }

        return new FlexCrmKeyManagementPort($active, $keys);
    }
}
