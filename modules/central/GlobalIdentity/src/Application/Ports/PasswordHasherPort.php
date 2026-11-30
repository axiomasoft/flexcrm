<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Application\Ports;

use SensitiveParameter;

interface PasswordHasherPort
{
    public function hash(#[SensitiveParameter] string $password): string;

    public function verify(#[SensitiveParameter] string $password, string $hash): bool;

    public function isArgon2id(string $hash): bool;
}
