<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure\Adapters;

use FlexCrm\Modules\GlobalIdentity\Application\Ports\TwoFactorProviderPort;
use FlexCrm\Modules\GlobalIdentity\Domain\IdentityProblem;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Encryption\Encrypter;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use PragmaRX\Google2FA\Google2FA;
use SensitiveParameter;

final readonly class FortifyTwoFactorProvider implements TwoFactorProviderPort
{
    public function __construct(
        private Container $container,
        private Encrypter $cipher,
    ) {}

    public function generateSecretKey(): string
    {
        return $this->provider()->generateSecretKey();
    }

    public function qrCodeUrl(string $issuer, string $email, #[SensitiveParameter] string $secret): string
    {
        return $this->provider()->qrCodeUrl($issuer, $email, $secret);
    }

    public function encryptSecret(#[SensitiveParameter] string $secret): string
    {
        return $this->cipher->encrypt($secret, false);
    }

    public function decryptSecret(string $ciphertext): string
    {
        return $this->cipher->decrypt($ciphertext, false);
    }

    public function verifyCodeNewer(#[SensitiveParameter] string $secret, string $code, int $lastStep, int $window = 1): ?int
    {
        $this->assertAvailable();
        $step = $this->container->make(Google2FA::class)->verifyKeyNewer($secret, $code, $lastStep, $window);

        return is_int($step) ? $step : null;
    }
    private function provider(): TwoFactorAuthenticationProvider
    {
        $this->assertAvailable();

        return $this->container->make(TwoFactorAuthenticationProvider::class);
    }

    private function assertAvailable(): void
    {
        if (!$this->container->bound(TwoFactorAuthenticationProvider::class) || !class_exists(Google2FA::class)) {
            throw new IdentityProblem('identity_proof_unavailable', 503);
        }
    }
}
