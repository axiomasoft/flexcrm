<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Application\Actions;

use FlexCrm\Modules\Identity\Application\Ports\Clock;
use FlexCrm\Modules\Identity\Application\Ports\IdentityRepository;
use FlexCrm\Modules\Identity\Application\Ports\SessionRepository;
use FlexCrm\Modules\Identity\Application\Ports\TransactionManager;

final readonly class LogoutSessionAction
{
    public function __construct(
        private TransactionManager $transactions,
        private IdentityRepository $identities,
        private SessionRepository $sessions,
        private Clock $clock,
    ) {}

    public function execute(string $identity, string $sessionId): void
    {
        $this->transactions->transaction(function () use ($identity, $sessionId): void {
            $this->identities->lockActiveById($identity);
            $this->sessions->revokeSessionAndRefreshTokens($identity, $sessionId, $this->clock->now());
        });
    }
}
