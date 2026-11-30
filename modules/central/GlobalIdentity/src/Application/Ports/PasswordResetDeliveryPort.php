<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Application\Ports;

use SensitiveParameter;

interface PasswordResetDeliveryPort
{
    public function signingKey(): string;

    /** @return list<string> */
    public function verificationKeys(): array;

    public function encryptPayload(string $email, #[SensitiveParameter] string $token): string;

    /** @return array{email: string, token: string} */
    public function decryptPayload(string $ciphertext): array;

    public function sendResetEmail(string $email, #[SensitiveParameter] string $token): void;
}
