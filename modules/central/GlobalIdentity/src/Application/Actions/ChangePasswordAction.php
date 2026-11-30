<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Application\Actions;

use FlexCrm\Modules\GlobalIdentity\Application\Ports\ClockPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\IdentityRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\PasswordHasherPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\PasswordResetRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\TransactionManagerPort;
use FlexCrm\Modules\GlobalIdentity\Application\Services\RevocationCoordinator;
use FlexCrm\Modules\GlobalIdentity\Domain\IdentityProblem;
use SensitiveParameter;

final readonly class ChangePasswordAction
{
    public function __construct(
        private TransactionManagerPort $transactions,
        private IdentityRepositoryPort $identities,
        private PasswordResetRepositoryPort $resets,
        private PasswordHasherPort $hasher,
        private RevocationCoordinator $revocations,
        private ClockPort $clock,
    ) {}

    public function execute(
        string $identity,
        #[SensitiveParameter] string $current,
        #[SensitiveParameter] string $password,
    ): void {
        $hash = $this->hasher->hash($password);
        $this->transactions->transaction(function () use ($identity, $current, $hash): void {
            $user = $this->identities->lockActiveById($identity);
            if (!$this->hasher->verify($current, (string) ($user->password_hash ?? ''))) {
                throw new IdentityProblem('password_confirmation_required', 403);
            }
            $this->identities->updatePassword($identity, $hash, $this->clock->now());
            $this->resets->deleteForIdentity($identity);
            $this->revocations->bumpGlobal($identity, 'password_updated');
        });
    }
}
