<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Application\Actions;

use FlexCrm\Modules\Identity\Application\Ports\IdentityRepositoryPort;
use FlexCrm\Modules\Identity\Application\Ports\PasswordHasherPort;
use FlexCrm\Modules\Identity\Application\Ports\TransactionManagerPort;
use FlexCrm\Modules\Identity\Application\Ports\TwoFactorRepositoryPort;
use FlexCrm\Modules\Identity\Application\Services\RevocationCoordinator;
use FlexCrm\Modules\Identity\Domain\IdentityProblem;
use SensitiveParameter;

final readonly class DisableTwoFactorAction
{
    public function __construct(
        private TransactionManagerPort $transactions,
        private IdentityRepositoryPort $identities,
        private TwoFactorRepositoryPort $twoFactor,
        private PasswordHasherPort $hasher,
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
                throw new IdentityProblem('password_confirmation_required', 403);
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
