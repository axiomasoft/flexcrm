<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure;

use FlexCrm\Modules\GlobalIdentity\Application\Actions\RevokeAllSessionsAction;
use FlexCrm\Modules\GlobalIdentity\Application\Services\RevocationCoordinator;
use Illuminate\Database\Connection;

final readonly class RevocationService
{
    public function __construct(
        private RevokeAllSessionsAction $revokeAll,
        private RevocationCoordinator $coordinator,
    ) {}

    public function logoutAll(string $identity, bool $includeTokens, string $reason = 'logout_all'): void
    {
        $this->revokeAll->execute($identity, $includeTokens, $reason);
    }

    public function global(Connection $_db, string $identity, string $reason): int
    {
        return $this->coordinator->bumpGlobal($identity, $reason);
    }

    public function membership(Connection $_db, string $identity, string $account, int $epoch, string $reason, string $trace): void
    {
        $this->coordinator->recordMembershipRevocation($identity, $account, $epoch, $reason, $trace);
    }

    public function token(Connection $_db, string $identity, string $account, string $id, int $globalEpoch, ?string $trace = null): void
    {
        $this->coordinator->recordTokenRevocation($identity, $account, $id, $globalEpoch, $trace);
    }
}
