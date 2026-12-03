<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Application\Actions;

use FlexCrm\Modules\Identity\Application\Ports\Clock;
use FlexCrm\Modules\Identity\Application\Ports\IdentityRepository;
use FlexCrm\Modules\Identity\Application\Ports\PersonalAccessTokenRepository;
use FlexCrm\Modules\Identity\Application\Ports\TransactionManager;
use FlexCrm\Modules\Identity\Application\Services\RevocationCoordinator;

final readonly class RevokePersonalAccessTokenAction
{
    public function __construct(
        private TransactionManager $transactions,
        private IdentityRepository $identities,
        private PersonalAccessTokenRepository $tokens,
        private RevocationCoordinator $revocations,
        private Clock $clock,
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
