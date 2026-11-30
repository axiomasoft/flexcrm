<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Application\Services;

use FlexCrm\Modules\GlobalIdentity\Application\Ports\ClockPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\IdentityEventPublisherPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\IdentityRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\RevocationNotifierPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\RevocationRepositoryPort;

final readonly class RevocationCoordinator
{
    public const GLOBAL_ACCOUNT = '00000000-0000-0000-0000-000000000000';

    public function __construct(
        private IdentityRepositoryPort $identities,
        private RevocationRepositoryPort $revocations,
        private IdentityEventPublisherPort $events,
        private RevocationNotifierPort $notifier,
        private ClockPort $clock,
    ) {}

    /** The caller holds the identity row lock inside an active transaction. */
    public function bumpGlobal(string $identity, string $reason): int
    {
        $now = $this->clock->now();
        $epoch = $this->identities->incrementGlobalRevocationEpoch($identity);
        $this->revocations->revokeAllSessionsAndRefreshTokens($identity, $now);
        $this->revocations->upsertEpoch('global_identity', $identity, self::GLOBAL_ACCOUNT, $epoch, $reason, $now);
        $this->events->append('identity.revocation_epoch.bumped', $identity, [
            'identity_id' => $identity,
            'global_revocation_epoch' => $epoch,
        ]);
        $this->notifier->scheduleAfterCommit('rev:global:'.$identity, $epoch);

        return $epoch;
    }

    /** The caller holds the identity row lock inside an active transaction. */
    public function recordMembershipRevocation(
        string $identity,
        string $account,
        int $epoch,
        string $reason,
        string $trace,
    ): void {
        $this->revocations->upsertEpoch('account_member', $identity, $account, $epoch, $reason, $this->clock->now());
        $this->events->append('identity.membership.revoked', $identity, [
            'identity_id' => $identity,
            'account_id' => $account,
            'revocation_epoch' => $epoch,
            'reason' => $reason,
        ], $account, $trace);
        $this->notifier->scheduleAfterCommit('rev:acc:'.$account.':'.$identity, $epoch);
    }

    /** The caller holds the identity row lock and has already marked the PAT revoked. */
    public function recordTokenRevocation(
        string $identity,
        string $account,
        string $tokenId,
        int $globalEpoch,
        ?string $trace = null,
    ): void {
        $this->revocations->incrementPatEpoch($identity, $account);
        $this->events->append('identity.revocation_epoch.bumped', $identity, [
            'identity_id' => $identity,
            'global_revocation_epoch' => $globalEpoch,
            'pat_id' => $tokenId,
            'pat_revocation_epoch' => 1,
        ], $account, $trace);
        $this->notifier->scheduleAfterCommit('rev:pat:'.$tokenId, 1);
    }
}
