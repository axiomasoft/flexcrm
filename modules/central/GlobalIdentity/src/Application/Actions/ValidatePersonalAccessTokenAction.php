<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Application\Actions;

use FlexCrm\Modules\GlobalIdentity\Application\Ports\ClockPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\IdentityRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\MembershipRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Contracts\RevocationProof;
use FlexCrm\Modules\GlobalIdentity\Domain\IdentityProblem;
use FlexCrm\Modules\GlobalIdentity\Domain\PatPolicy;

final readonly class ValidatePersonalAccessTokenAction
{
    public function __construct(
        private IdentityRepositoryPort $identities,
        private MembershipRepositoryPort $memberships,
        private RevocationProof $proof,
        private ClockPort $clock,
    ) {}

    /** @param array<mixed>|null $abilities */
    public function execute(
        string $tokenId,
        string $identityId,
        string $accountId,
        int $issuedAccountEpoch,
        string $principalType,
        ?array $abilities,
        ?int $expiresAtTimestamp,
        bool $revoked,
        bool $sanctumValid,
    ): bool {
        if (!$sanctumValid || $revoked || $expiresAtTimestamp === null
            || $expiresAtTimestamp <= $this->clock->timestamp() || $principalType !== 'api_key') {
            return false;
        }
        try {
            PatPolicy::abilities($abilities);
            $identity = $this->identities->findActiveById($identityId);
            $membership = $this->memberships->requireActiveAccount($identityId, $accountId);
            if ($identity === null || (int) $membership->account_revocation_epoch !== $issuedAccountEpoch) {
                return false;
            }
            $this->proof->verify([
                'rev:pat:'.$tokenId => 0,
                'rev:global:'.$identity->id => (int) $identity->global_revocation_epoch,
                'rev:acc:'.$accountId.':'.$identity->id => (int) $membership->account_revocation_epoch,
            ]);

            return true;
        } catch (IdentityProblem $error) {
            if ($error->status === 503) {
                throw $error;
            }

            return false;
        }
    }
}
