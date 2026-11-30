<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure\Adapters;

use FlexCrm\Modules\GlobalIdentity\Application\Ports\PasswordHasherPort;
use SensitiveParameter;

final readonly class Argon2PasswordHasher implements PasswordHasherPort
{
    public function hash(#[SensitiveParameter] string $password): string
    {
        return password_hash($password, PASSWORD_ARGON2ID);
    }

    public function verify(#[SensitiveParameter] string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }

    public function isArgon2id(string $hash): bool
    {
        return password_get_info($hash)['algoName'] === 'argon2id';
    }
}
