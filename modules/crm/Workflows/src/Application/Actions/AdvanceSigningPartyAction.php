<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use FlexCrm\Modules\Workflows\Application\Dtos\AdvanceSigningPartyInput;
use FlexCrm\Modules\Workflows\Infrastructure\Repositories\AdvanceSigningPartyRepository;
use Illuminate\Database\ConnectionInterface;

/**
 * Advances a signing party strictly after verified Files evidence or provider terminal outcome
 * within a local Workflows transaction.
 *
 * Manual drag-to-signed is prohibited: `confirmed` requires a verified `evidenceId` bound to
 * the exact envelope source revision, digest, party, attempt, and operationId.
 */
final readonly class AdvanceSigningPartyAction
{
    public function __construct(
        private AdvanceSigningPartyRepository $repository = new AdvanceSigningPartyRepository(),
    ) {}

    /**
     * @return array{
     *     applied: bool,
     *     attemptRef: string,
     *     attemptState: string,
     *     partyId: string,
     *     partyState: string,
     *     envelopeRef: string,
     *     envelopeState: string,
     *     nextPartyId: ?string
     * }
     */
    #[\NoDiscard]
    public function execute(
        ConnectionInterface $db,
        string $companyId,
        AdvanceSigningPartyInput $input,
    ): array {
        return $this->repository->applyVerifiedOutcome($db, $companyId, $input);
    }
}
