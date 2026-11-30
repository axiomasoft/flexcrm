<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Application\Actions;

use FlexCrm\Modules\GlobalIdentity\Application\Ports\ClockPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\IdentityRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\PersonalAccessTokenRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\TransactionManagerPort;
use FlexCrm\Modules\GlobalIdentity\Application\Services\RevocationCoordinator;

final readonly class RevokePersonalAccessTokenAction
{
    public function __construct(
        private TransactionManagerPort $transactions,
        private IdentityRepositoryPort $identities,
        private PersonalAccessTokenRepositoryPort $tokens,
        private RevocationCoordinator $revocations,
        private ClockPort $clock,
    ) {}

    public function execute(string $identity, string $account, string $tokenId, ?string $trace = null): void
    {
        $this->transactions->transaction(function () use ($identity, $account, $tokenId, $trace): void {
            $principal = $this->identities->lockActiveById($identity);
            if ($this->tokens->markRevoked($tokenId, $identity, $account, $this->clock->now())) {
                $this->revocations->recordTokenRevocation(
                    $identity,
                    $account,
                    $tokenId,
                    (int) $principal->global_revocation_epoch,
                    $trace,
                );
            }
        });
    }
}
