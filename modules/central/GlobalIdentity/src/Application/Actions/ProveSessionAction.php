<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Application\Actions;

use FlexCrm\Modules\GlobalIdentity\Application\Ports\ClockPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\SessionRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\TransactionManagerPort;
use FlexCrm\Modules\GlobalIdentity\Contracts\RevocationProof;
use FlexCrm\Modules\GlobalIdentity\Domain\IdentityProblem;
use SensitiveParameter;

final readonly class ProveSessionAction
{
    public function __construct(
        private TransactionManagerPort $transactions,
        private SessionRepositoryPort $sessions,
        private RevocationProof $proof,
        private ClockPort $clock,
    ) {}

    public function execute(string $identity, string $sessionId, #[SensitiveParameter] string $secret): object
    {
        $this->transactions->refuseInsideTransaction('identity_proof_unavailable');
        $now = $this->clock->now();
        $row = $this->sessions->findLiveSessionBySecretDigest($identity, $sessionId, hash('sha256', $secret), $now)
            ?? throw new IdentityProblem('unauthenticated', 401);

        $this->proof->verify(['rev:global:'.$identity => (int) $row->issued_global_epoch]);
        $seen = $this->clock->now();
        $this->sessions->touchSession($sessionId, $seen, $seen->modify('+2 hours'));

        return $row;
    }
}
