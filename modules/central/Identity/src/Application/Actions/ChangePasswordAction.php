<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Application\Actions;

use FlexCrm\Modules\Identity\Application\Ports\Clock;
use FlexCrm\Modules\Identity\Application\Ports\IdentityRepository;
use FlexCrm\Modules\Identity\Application\Ports\PasswordHasher;
use FlexCrm\Modules\Identity\Application\Ports\PasswordResetRepository;
use FlexCrm\Modules\Identity\Application\Ports\TransactionManager;
use FlexCrm\Modules\Identity\Application\Services\RevocationCoordinator;
use FlexCrm\Modules\Identity\Domain\Problems\IdentityProblems;
use SensitiveParameter;

final readonly class ChangePasswordAction
{
    public function __construct(
        private TransactionManager $transactions,
        private IdentityRepository $identities,
        private PasswordResetRepository $resets,
        private PasswordHasher $hasher,
        private RevocationCoordinator $revocations,
        private Clock $clock,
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
                throw IdentityProblems::forCode('password_confirmation_required', 403);
            }
            $this->identities->updatePassword($identity, $hash, $this->clock->now());
            $this->resets->deleteForIdentity($identity);
            $this->revocations->bumpGlobal($identity, 'password_updated');
        });
    }
}
