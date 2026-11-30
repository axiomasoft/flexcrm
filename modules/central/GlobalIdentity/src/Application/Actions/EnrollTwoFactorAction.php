<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Application\Actions;

use FlexCrm\Modules\GlobalIdentity\Application\Ports\IdentityRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\PasswordHasherPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\TransactionManagerPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\TwoFactorProviderPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\TwoFactorRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Domain\IdentityProblem;
use SensitiveParameter;

final readonly class EnrollTwoFactorAction
{
    public function __construct(
        private TransactionManagerPort $transactions,
        private IdentityRepositoryPort $identities,
        private TwoFactorRepositoryPort $twoFactor,
        private TwoFactorProviderPort $provider,
        private PasswordHasherPort $hasher,
        private VerifyTwoFactorAction $verifyTwoFactor,
    ) {}

    /** @return array<string, mixed> */
    public function execute(string $identity, #[SensitiveParameter] string $password, ?string $code): array
    {
        return $this->transactions->transaction(function () use ($identity, $password, $code): array {
            $user = $this->identities->lockActiveById($identity);
            if (!is_string($user->password_hash) || !$this->hasher->verify($password, $user->password_hash)) {
                throw new IdentityProblem('password_confirmation_required', 403);
            }
            if ($user->mfa_enabled) {
                throw new IdentityProblem('two_factor_already_enabled', 409);
            }
            if ($code === null) {
                $secret = $this->provider->generateSecretKey();
                $this->twoFactor->storePendingSecret($identity, $this->provider->encryptSecret($secret));

                return [
                    'confirmed' => false,
                    'otpauth_url' => $this->provider->qrCodeUrl('FlexCRM', $user->primary_email, $secret),
                ];
            }
            $step = $this->verifyTwoFactor->verifyTotpStep($user, $code);
            $codes = array_map(static fn (): string => bin2hex(random_bytes(16)), range(1, 8));
            $hashes = array_map(static fn (string $value): string => hash('sha256', $value), $codes);
            $this->twoFactor->enableTwoFactor($identity, $step, $hashes);

            return ['confirmed' => true, 'recovery_codes' => $codes];
        });
    }
}
