<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Application\Ports;

use SensitiveParameter;

interface RegistrationDelivery
{
    public function encrypt(string $email, #[SensitiveParameter] string $token): string;

    /** @return array{email: string, token: string} */
    public function decrypt(#[SensitiveParameter] string $ciphertext): array;

    public function send(string $email, #[SensitiveParameter] string $token): void;
}
