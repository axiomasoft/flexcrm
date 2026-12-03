<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Application\Actions;

use FlexCrm\Modules\Identity\Application\Ports\ClockPort;
use FlexCrm\Modules\Identity\Application\Ports\IdentityRepositoryPort;
use FlexCrm\Modules\Identity\Application\Ports\MembershipRepositoryPort;
use FlexCrm\Modules\Identity\Contracts\RevocationProof;
use FlexCrm\Modules\Identity\Domain\IdentityProblem;
use FlexCrm\Modules\Identity\Domain\PatPolicy;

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
