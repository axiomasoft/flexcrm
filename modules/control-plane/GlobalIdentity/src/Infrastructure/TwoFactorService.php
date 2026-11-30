<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure;

use FlexCrm\Modules\GlobalIdentity\Domain\IdentityProblem;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Database\Connection;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use PragmaRX\Google2FA\Google2FA;
use SensitiveParameter;

final readonly class TwoFactorService
{
    public function __construct(
        private IdentityService $identities,
        private IdentityDatabase $database,
        private TwoFactorAuthenticationProvider $provider,
        private Google2FA $totp,
        private Encrypter $cipher,
    ) {}

    public function enroll(string $identity, #[SensitiveParameter] string $password, ?string $code): array
    {
        return $this->database->transaction(function (Connection $db) use ($identity, $password, $code): array {
            $user = $this->confirmPassword($db, $identity, $password);
            if ($user->mfa_enabled) {
                throw new IdentityProblem('two_factor_already_enabled', 409);
            }
            $users = $this->identities->active($db)->where('id', $identity);
            if ($code === null) {
                $secret = $this->provider->generateSecretKey();
                $users->update(['mfa_secret' => $this->cipher->encrypt($secret, false), 'mfa_last_step' => null]);

                return ['confirmed' => false, 'otpauth_url' => $this->provider->qrCodeUrl('FlexCRM', $user->primary_email, $secret)];
            }
            $step = $this->step($user, $code);
            $codes = array_map(static fn (): string => bin2hex(random_bytes(16)), range(1, 8));
            $users->update([
                'mfa_enabled' => true, 'mfa_last_step' => $step,
                'mfa_recovery_hashes' => json_encode(array_map(static fn (string $code): string => hash('sha256', $code), $codes), JSON_THROW_ON_ERROR),
            ]);

            return ['confirmed' => true, 'recovery_codes' => $codes];
        });
    }

    public function challenge(Connection $db, object $user, ?string $code, ?string $recovery): void
    {
        if (!$user->mfa_enabled) {
            throw self::invalid();
        }
        $users = $this->identities->active($db)->where('id', $user->id);
        if ($code !== null) {
            $users->update(['mfa_last_step' => $this->step($user, $code)]);

            return;
        }
        $hash = hash('sha256', $recovery ?? '');
        $hashes = json_decode($user->mfa_recovery_hashes, true, flags: JSON_THROW_ON_ERROR);
        foreach ($hashes as $index => $expected) {
            if (hash_equals($expected, $hash)) {
                unset($hashes[$index]);
                $users->update(['mfa_recovery_hashes' => json_encode(array_values($hashes), JSON_THROW_ON_ERROR)]);

                return;
            }
        }

        throw self::invalid();
    }

    public function disable(string $identity, #[SensitiveParameter] string $password, ?string $code, ?string $recovery): void
    {
        $this->database->transaction(function (Connection $db) use ($identity, $password, $code, $recovery): void {
            $user = $this->confirmPassword($db, $identity, $password);
            if ($user->mfa_enabled) {
                $this->challenge($db, $user, $code, $recovery);
            }
            $this->identities->active($db)->where('id', $identity)->update([
                'mfa_enabled' => false, 'mfa_secret' => null, 'mfa_recovery_hashes' => '[]', 'mfa_last_step' => null,
            ]);
        });
    }

    private function confirmPassword(Connection $db, string $identity, #[SensitiveParameter] string $password): object
    {
        $user = $this->identities->lock($db, $identity);
        if (!is_string($user->password_hash) || !password_verify($password, $user->password_hash)) {
            throw new IdentityProblem('password_confirmation_required', 403);
        }

        return $user;
    }

    private function step(object $user, string $code): int
    {
        if (!is_string($user->mfa_secret) || preg_match('/\A[0-9]{6}\z/', $code) !== 1) {
            throw self::invalid();
        }
        $secret = $this->cipher->decrypt($user->mfa_secret, false);
        $step = $this->totp->verifyKeyNewer($secret, $code, (int) ($user->mfa_last_step ?? 0), 1);
        if (!is_int($step)) {
            throw self::invalid();
        }

        return $step;
    }

    private static function invalid(): IdentityProblem
    {
        return new IdentityProblem('invalid_two_factor_code', 422);
    }
}
