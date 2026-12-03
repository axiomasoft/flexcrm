<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Application\Actions;

use FlexCrm\Modules\Identity\Application\Ports\Clock;
use FlexCrm\Modules\Identity\Application\Ports\IdentityRepository;
use FlexCrm\Modules\Identity\Application\Ports\RevocationRepository;
use FlexCrm\Modules\Identity\Application\Ports\TransactionManager;
use FlexCrm\Modules\Identity\Application\Services\RevocationCoordinator;

final readonly class RevokeAllSessionsAction
{
    public function __construct(
        private TransactionManager $transactions,
        private IdentityRepository $identities,
        private RevocationRepository $revocationRepo,
        private RevocationCoordinator $revocations,
        private Clock $clock,
    ) {}

    public function execute(string $identity, bool $includeTokens, string $reason = 'logout_all'): void
    {
        $this->transactions->transaction(function () use ($identity, $includeTokens, $reason): void {
            $this->identities->lockActiveById($identity);
            $epoch = $this->revocations->bumpGlobal($identity, $reason);
            if ($includeTokens) {
                $revoked = $this->revocationRepo->revokeAllActivePersonalAccessTokens($identity, $this->clock->now());
                foreach ($revoked as $token) {
                    $this->revocations->recordTokenRevocation($identity, $token->account_id, $token->id, $epoch);
                }
            }
        });
    }
}
