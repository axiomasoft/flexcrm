<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Infrastructure\Queue;

use App\Operations\CrmOperationIntentHandler;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Workflows\Application\Actions\AdvanceSigningPartyAction;
use FlexCrm\Modules\Workflows\Application\Dtos\AdvanceSigningPartyInput;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Modules\Workflows\Infrastructure\Repositories\AdvanceSigningPartyRepository;
use Illuminate\Database\ConnectionInterface;

/**
 * Fenced worker for `workflows.signing.dispatch` durable intents.
 *
 * Uses the persisted attempt ID and child key for Files evidence requests,
 * keeps external I/O outside DB transactions (S04), and applies confirmed
 * outcomes only under the active lease and matching domain state.
 */
final readonly class SigningAttemptWorker implements CrmOperationIntentHandler
{
    public const string KIND = 'workflows.signing.dispatch';
    public const string EVIDENCE_KIND = 'workflows.signing.evidence';

    public function __construct(
        private AdvanceSigningPartyRepository $repository = new AdvanceSigningPartyRepository(),
        private AdvanceSigningPartyAction $advanceAction = new AdvanceSigningPartyAction(),
    ) {}

    public function kind(): string
    {
        return self::KIND;
    }

    public function maxReconciliationAttempts(): int
    {
        return 10;
    }

    public function authorize(ScopeContext $scope, string $actorId, string $subjectId, string $action): void
    {
        if ($scope->scopeId === null || $scope->actorId !== $actorId || $subjectId === '') {
            throw WorkflowsProblems::fromCode('signing_dispatch_denied', 403, 'Signing attempt dispatch denied.');
        }
    }

    public function reconcile(array $command, int $deadlineNs): ?array
    {
        if (hrtime(true) >= $deadlineNs) {
            return ['state' => 'uncertain', 'error_code' => 'deadline_exceeded'];
        }

        return null;
    }

    public function submit(array $command, int $deadlineNs): array
    {
        if (hrtime(true) >= $deadlineNs) {
            return ['state' => 'uncertain', 'error_code' => 'deadline_exceeded'];
        }

        return [
            'state' => 'succeeded',
            'result_ref' => (string) ($command['subject_id'] ?? ''),
        ];
    }

    public function project(array $command, array $outcome): void {}

    /**
     * Marks an attempt as dispatched to the simulator and applies verified outcome
     * once Files evidence is confirmed.
     *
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
    public function applyEvidenceOutcome(
        ConnectionInterface $db,
        string $companyId,
        AdvanceSigningPartyInput $input,
    ): array {
        return $this->advanceAction->execute($db, $companyId, $input);
    }

    public function recordDispatch(
        ConnectionInterface $db,
        string $companyId,
        string $attemptId,
        string $providerOperationRef,
        string $state = 'verifying',
    ): void {
        $this->repository->markAttemptDispatched($db, $companyId, $attemptId, $providerOperationRef, $state);
    }
}
