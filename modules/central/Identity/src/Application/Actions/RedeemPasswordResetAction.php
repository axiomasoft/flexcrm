<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Application\Actions;

use FlexCrm\Modules\Identity\Application\Ports\Clock;
use FlexCrm\Modules\Identity\Application\Ports\IdentityRepository;
use FlexCrm\Modules\Identity\Application\Ports\PasswordHasher;
use FlexCrm\Modules\Identity\Application\Ports\PasswordResetDelivery;
use FlexCrm\Modules\Identity\Application\Ports\PasswordResetRepository;
use FlexCrm\Modules\Identity\Application\Ports\TransactionManager;
use FlexCrm\Modules\Identity\Application\Services\RevocationCoordinator;
use FlexCrm\Modules\Identity\Domain\Problems\IdentityProblems;
use FlexCrm\Modules\Identity\Domain\ResetToken;
use SensitiveParameter;

final readonly class RedeemPasswordResetAction
{
    public function __construct(
        private TransactionManager $transactions,
        private IdentityRepository $identities,
        private PasswordResetRepository $resets,
        private PasswordResetDelivery $delivery,
        private PasswordHasher $hasher,
        private RevocationCoordinator $revocations,
        private Clock $clock,
    ) {}

    public function execute(
        string $email,
        #[SensitiveParameter] string $token,
        #[SensitiveParameter] string $password,
    ): void {
        if (!ResetToken::authentic($token, $this->delivery->verificationKeys())) {
            throw IdentityProblems::forCode('invalid_reset_token', 422);
        }
        $hash = $this->hasher->hash($password);
        $this->transactions->transaction(function () use ($email, $token, $hash): void {
            $current = $this->identities->lockActiveByEmail($email);
            if ($current === null) {
                throw IdentityProblems::forCode('invalid_reset_token', 422);
            }
            $now = $this->clock->now();
            $row = $this->resets->findValidResetToken(
                $current->id,
                hash('sha256', $token),
                (int) $current->global_revocation_epoch,
                $now,
            );
            if ($row === null) {
                throw IdentityProblems::forCode('invalid_reset_token', 422);
            }
            $this->identities->updatePassword($current->id, $hash, $now);
            $this->resets->deleteForIdentity($current->id);
            $this->revocations->bumpGlobal($current->id, 'password_reset');
        });
    }
}
