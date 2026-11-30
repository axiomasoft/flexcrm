<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Application\Ports;

use SensitiveParameter;

interface TwoFactorProviderPort
{
    public function generateSecretKey(): string;

    public function qrCodeUrl(string $issuer, string $email, #[SensitiveParameter] string $secret): string;

    public function encryptSecret(#[SensitiveParameter] string $secret): string;

    public function decryptSecret(string $ciphertext): string;

    public function verifyCodeNewer(#[SensitiveParameter] string $secret, string $code, int $lastStep, int $window = 1): ?int;
}
