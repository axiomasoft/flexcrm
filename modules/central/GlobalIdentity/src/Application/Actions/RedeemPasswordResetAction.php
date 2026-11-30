<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Application\Actions;

use FlexCrm\Modules\GlobalIdentity\Application\Ports\ClockPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\IdentityRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\PasswordHasherPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\PasswordResetDeliveryPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\PasswordResetRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\TransactionManagerPort;
use FlexCrm\Modules\GlobalIdentity\Application\Services\RevocationCoordinator;
use FlexCrm\Modules\GlobalIdentity\Domain\IdentityProblem;
use FlexCrm\Modules\GlobalIdentity\Domain\ResetToken;
use SensitiveParameter;

final readonly class RedeemPasswordResetAction
{
    public function __construct(
        private TransactionManagerPort $transactions,
        private IdentityRepositoryPort $identities,
        private PasswordResetRepositoryPort $resets,
        private PasswordResetDeliveryPort $delivery,
        private PasswordHasherPort $hasher,
        private RevocationCoordinator $revocations,
        private ClockPort $clock,
    ) {}

    public function execute(
        string $email,
        #[SensitiveParameter] string $token,
        #[SensitiveParameter] string $password,
    ): void {
        if (!ResetToken::authentic($token, $this->delivery->verificationKeys())) {
            throw new IdentityProblem('invalid_reset_token', 422);
        }
        $hash = $this->hasher->hash($password);
        $this->transactions->transaction(function () use ($email, $token, $hash): void {
            $current = $this->identities->lockActiveByEmail($email);
            if ($current === null) {
                throw new IdentityProblem('invalid_reset_token', 422);
            }
            $now = $this->clock->now();
            $row = $this->resets->findValidResetToken(
                $current->id,
                hash('sha256', $token),
                (int) $current->global_revocation_epoch,
                $now,
            );
            if ($row === null) {
                throw new IdentityProblem('invalid_reset_token', 422);
            }
            $this->identities->updatePassword($current->id, $hash, $now);
            $this->resets->deleteForIdentity($current->id);
            $this->revocations->bumpGlobal($current->id, 'password_reset');
        });
    }
}
