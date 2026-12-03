<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Application\Actions;

use FlexCrm\Modules\Identity\Application\Ports\IdentityRepository;
use FlexCrm\Modules\Identity\Application\Ports\PasswordHasher;
use FlexCrm\Modules\Identity\Application\Ports\TransactionManager;
use FlexCrm\Modules\Identity\Application\Ports\TwoFactorProvider;
use FlexCrm\Modules\Identity\Application\Ports\TwoFactorRepository;
use FlexCrm\Modules\Identity\Domain\Problems\IdentityProblems;
use SensitiveParameter;

final readonly class EnrollTwoFactorAction
{
    public function __construct(
        private TransactionManager $transactions,
        private IdentityRepository $identities,
        private TwoFactorRepository $twoFactor,
        private TwoFactorProvider $provider,
        private PasswordHasher $hasher,
        private VerifyTwoFactorAction $verifyTwoFactor,
    ) {}

    /** @return array<string, mixed> */
    public function execute(string $identity, #[SensitiveParameter] string $password, ?string $code): array
    {
        return $this->transactions->transaction(function () use ($identity, $password, $code): array {
            $user = $this->identities->lockActiveById($identity);
            if (!is_string($user->password_hash) || !$this->hasher->verify($password, $user->password_hash)) {
                throw IdentityProblems::forCode('password_confirmation_required', 403);
            }
            if ($user->mfa_enabled) {
                throw IdentityProblems::forCode('two_factor_already_enabled', 409);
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
