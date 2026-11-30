<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure\Adapters;

use FlexCrm\Modules\GlobalIdentity\Application\Ports\PasswordResetDeliveryPort;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\Identity;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\PasswordResetMail;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use SensitiveParameter;

final readonly class LaravelPasswordResetDelivery implements PasswordResetDeliveryPort
{
    public function __construct(private Encrypter $cipher) {}

    public function signingKey(): string
    {
        return $this->cipher->getKey();
    }

    public function verificationKeys(): array
    {
        return $this->cipher->getAllKeys();
    }

    public function encryptPayload(string $email, #[SensitiveParameter] string $token): string
    {
        return $this->cipher->encrypt(
            json_encode(['email' => $email, 'token' => $token], JSON_THROW_ON_ERROR),
            false,
        );
    }

    public function decryptPayload(string $ciphertext): array
    {
        $decoded = json_decode($this->cipher->decrypt($ciphertext, false), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($decoded) || !is_string($decoded['email'] ?? null) || !is_string($decoded['token'] ?? null)) {
            throw new RuntimeException('Invalid password reset queue payload.');
        }

        return ['email' => $decoded['email'], 'token' => $decoded['token']];
    }

    public function sendResetEmail(string $email, #[SensitiveParameter] string $token): void
    {
        $user = (new Identity())->forceFill(['primary_email' => $email]);
        $mail = (new ResetPassword($token))->toMail($user);
        Notification::route('mail', $user->primary_email)->notify(new PasswordResetMail($mail));
    }
}
