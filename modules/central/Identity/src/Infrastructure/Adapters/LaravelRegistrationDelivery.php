<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Infrastructure\Adapters;

use FlexCrm\Modules\Identity\Application\Ports\RegistrationDelivery;
use FlexCrm\Modules\Identity\Domain\Problems\IdentityProblems;
use FlexCrm\Modules\Identity\Infrastructure\RegistrationVerificationMail;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Support\Facades\Notification;
use SensitiveParameter;
use Throwable;

final readonly class LaravelRegistrationDelivery implements RegistrationDelivery
{
    public function __construct(private Encrypter $cipher) {}

    public function encrypt(string $email, #[SensitiveParameter] string $token): string
    {
        return $this->cipher->encrypt(json_encode(['email' => $email, 'token' => $token], JSON_THROW_ON_ERROR), false);
    }

    public function decrypt(#[SensitiveParameter] string $ciphertext): array
    {
        $payload = json_decode($this->cipher->decrypt($ciphertext, false), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($payload) || !is_string($payload['email'] ?? null) || !is_string($payload['token'] ?? null)) {
            throw IdentityProblems::forCode('registration_delivery_unavailable', 503);
        }

        return ['email' => $payload['email'], 'token' => $payload['token']];
    }

    public function send(string $email, #[SensitiveParameter] string $token): void
    {
        $url = config('auth_idp.registration_verify_url', 'https://flex1.ru/verify-email');
        $mailer = config('mail.default');
        // A log mailer or logging failover would write a live proof to the logs.
        if (!is_string($mailer) || !in_array(config('mail.mailers.'.$mailer.'.transport'),
            ['smtp', 'sendmail', 'ses', 'ses-v2', 'postmark', 'resend', 'mailgun'], true)) {
            throw IdentityProblems::forCode('registration_delivery_unavailable', 503);
        }
        if (!is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false
            || parse_url($url, PHP_URL_SCHEME) !== 'https'
            || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys(parse_url($url))) !== []) {
            throw IdentityProblems::forCode('registration_delivery_unavailable', 503);
        }
        // The portal reads the fragment and submits the token in the verification POST.
        try {
            Notification::route('mail', $email)->notify(new RegistrationVerificationMail($url.'#token='.$token, $mailer));
        } catch (Throwable) {
            throw IdentityProblems::forCode('registration_delivery_unavailable', 503);
        }
    }
}
