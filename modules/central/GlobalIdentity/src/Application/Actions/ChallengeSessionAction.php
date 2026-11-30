<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Application\Actions;

use FlexCrm\Modules\GlobalIdentity\Application\Ports\IdentityRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\TransactionManagerPort;
use FlexCrm\Modules\GlobalIdentity\Domain\IdentityProblem;

final readonly class ChallengeSessionAction
{
    public function __construct(
        private TransactionManagerPort $transactions,
        private IdentityRepositoryPort $identities,
        private VerifyTwoFactorAction $verifyTwoFactor,
        private OpenSessionAction $openSession,
    ) {}

    /** @return array{0: object, 1: array{session_id: string, secret: string, refresh_token: string}} */
    public function execute(
        string $identity,
        int $epoch,
        string $device,
        ?string $ip,
        ?string $code,
        ?string $recovery,
    ): array {
        return $this->transactions->transaction(function () use ($identity, $epoch, $device, $ip, $code, $recovery): array {
            $user = $this->identities->lockActiveById($identity);
            if ((int) $user->global_revocation_epoch !== $epoch || !is_string($user->password_hash)) {
                throw new IdentityProblem('unauthenticated', 401);
            }
            $this->verifyTwoFactor->execute($user, $code, $recovery);

            return [$user, $this->openSession->execute($identity, $epoch, $user->password_hash, $ip, $device, true)];
        });
    }
}
