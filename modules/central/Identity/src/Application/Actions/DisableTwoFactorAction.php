<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Application\Actions;

use FlexCrm\Modules\Identity\Application\Ports\IdentityRepository;
use FlexCrm\Modules\Identity\Application\Ports\PasswordHasher;
use FlexCrm\Modules\Identity\Application\Ports\TransactionManager;
use FlexCrm\Modules\Identity\Application\Ports\TwoFactorRepository;
use FlexCrm\Modules\Identity\Application\Services\RevocationCoordinator;
use FlexCrm\Modules\Identity\Domain\Problems\IdentityProblems;
use SensitiveParameter;

final readonly class DisableTwoFactorAction
{
    public function __construct(
        private TransactionManager $transactions,
        private IdentityRepository $identities,
        private TwoFactorRepository $twoFactor,
        private PasswordHasher $hasher,
        private VerifyTwoFactorAction $verifyTwoFactor,
        private RevocationCoordinator $revocations,
    ) {}

    public function execute(
        string $identity,
        #[SensitiveParameter] string $password,
        ?string $code,
        ?string $recovery,
    ): void {
        $this->transactions->transaction(function () use ($identity, $password, $code, $recovery): void {
            $user = $this->identities->lockActiveById($identity);
            if (!is_string($user->password_hash) || !$this->hasher->verify($password, $user->password_hash)) {
                throw IdentityProblems::forCode('password_confirmation_required', 403);
            }
            $wasEnabled = (bool) $user->mfa_enabled;
            if ($wasEnabled) {
                $this->verifyTwoFactor->execute($user, $code, $recovery);
            }
            $this->twoFactor->disableTwoFactor($identity);
            if ($wasEnabled) {
                $this->revocations->bumpGlobal($identity, 'two_factor_disabled');
            }
        });
    }
}
