<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Application\Actions;

use FlexCrm\Modules\Identity\Application\Ports\Clock;
use FlexCrm\Modules\Identity\Application\Ports\SessionRepository;
use FlexCrm\Modules\Identity\Application\Ports\TransactionManager;
use FlexCrm\Modules\Identity\Contracts\RevocationProof;
use FlexCrm\Modules\Identity\Domain\Problems\IdentityProblems;
use SensitiveParameter;

final readonly class ProveSessionAction
{
    public function __construct(
        private TransactionManager $transactions,
        private SessionRepository $sessions,
        private RevocationProof $proof,
        private Clock $clock,
    ) {}

    public function execute(string $identity, string $sessionId, #[SensitiveParameter] string $secret): object
    {
        $this->transactions->refuseInsideTransaction('identity_proof_unavailable');
        $now = $this->clock->now();
        $row = $this->sessions->findLiveSessionBySecretDigest($identity, $sessionId, hash('sha256', $secret), $now)
            ?? throw IdentityProblems::forCode('unauthenticated', 401);

        $this->proof->verify(['rev:global:'.$identity => (int) $row->issued_global_epoch]);
        $seen = $this->clock->now();
        $this->sessions->touchSession($sessionId, $seen, $seen->modify('+2 hours'));

        return $row;
    }
}
