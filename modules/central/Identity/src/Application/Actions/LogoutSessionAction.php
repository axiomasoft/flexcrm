<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Application\Actions;

use FlexCrm\Modules\Identity\Application\Ports\ClockPort;
use FlexCrm\Modules\Identity\Application\Ports\IdentityRepositoryPort;
use FlexCrm\Modules\Identity\Application\Ports\SessionRepositoryPort;
use FlexCrm\Modules\Identity\Application\Ports\TransactionManagerPort;

final readonly class LogoutSessionAction
{
    public function __construct(
        private TransactionManagerPort $transactions,
        private IdentityRepositoryPort $identities,
        private SessionRepositoryPort $sessions,
        private ClockPort $clock,
    ) {}

    public function execute(string $identity, string $sessionId): void
    {
        $this->transactions->transaction(function () use ($identity, $sessionId): void {
            $this->identities->lockActiveById($identity);
            $this->sessions->revokeSessionAndRefreshTokens($identity, $sessionId, $this->clock->now());
        });
    }
}
