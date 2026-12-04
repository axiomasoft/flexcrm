<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Services;

use DateTimeImmutable;
use FlexCrm\Modules\Workflows\Domain\Contracts\OooDelegationRepository;
use FlexCrm\Modules\Workflows\Domain\Entities\ApprovalBallot;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;

/**
 * Segregation of Duties (SoD) evaluator with full OOO delegation chain expansion
 * and weighted quorum tallying.
 */
final readonly class SodConflictEvaluator
{
    public const int MAX_OOO_CHAIN_DEPTH = 5;

    public function __construct(
        private ?OooDelegationRepository $delegations = null,
    ) {}

    /**
     * Resolves effective approver through active OOO delegations and rejects any direct
     * or delegated self-approval (`requester_user_id === effective_approver`).
     *
     * @return array{effective_approver_id: string, delegation_chain: list<string>}
     */
    #[\NoDiscard]
    public function assertNoSodConflict(
        string $companyId,
        string $requesterUserId,
        string $intendedApproverUserId,
        ?DateTimeImmutable $at = null,
        ?string $actingUserId = null,
    ): array {
        if ($requesterUserId === $intendedApproverUserId) {
            throw WorkflowsProblems::fromCode(
                'sod_violation',
                403,
                'Requester cannot approve their own workflow request (SoD violation).',
            );
        }

        $now = $at ?? new DateTimeImmutable('now');
        $chain = [$intendedApproverUserId];
        $cursor = $intendedApproverUserId;
        $visited = [$intendedApproverUserId => true];

        if ($this->delegations !== null) {
            for ($hop = 0; $hop < self::MAX_OOO_CHAIN_DEPTH; ++$hop) {
                $active = $this->delegations->listActiveForDelegator($companyId, $cursor, $now);
                $delegate = null;
                foreach ($active as $delegation) {
                    if ($delegation->isActiveAt($now)) {
                        $delegate = $delegation->delegateUserId;
                        break;
                    }
                }
                if ($delegate === null) {
                    break;
                }
                if ($delegate === $requesterUserId) {
                    throw WorkflowsProblems::fromCode(
                        'sod_violation',
                        403,
                        'OOO delegation chain resolves back to the requester (SoD bypass blocked).',
                    );
                }
                if (isset($visited[$delegate])) {
                    throw WorkflowsProblems::fromCode(
                        'sod_violation',
                        403,
                        'Cyclic OOO delegation chain detected.',
                    );
                }
                $visited[$delegate] = true;
                $chain[] = $delegate;
                $cursor = $delegate;
            }
        }

        $effectiveApprover = $actingUserId ?? $cursor;
        if ($effectiveApprover === $requesterUserId) {
            throw WorkflowsProblems::fromCode(
                'sod_violation',
                403,
                'Effective approver matches requester (SoD violation).',
            );
        }

        // Also ensure acting user is authorized (either original approver or resolved OOO delegate).
        if ($actingUserId !== null && $actingUserId !== $intendedApproverUserId && ! in_array($actingUserId, $chain, true)) {
            $isDelegatedToActor = false;
            if ($this->delegations !== null) {
                foreach ($this->delegations->listActiveForDelegate($companyId, $actingUserId, $now) as $delegation) {
                    if ($delegation->isActiveAt($now) && in_array($delegation->delegatorUserId, $chain, true)) {
                        $isDelegatedToActor = true;
                        break;
                    }
                }
            }
            if (! $isDelegatedToActor) {
                throw WorkflowsProblems::fromCode(
                    'approval_not_assigned',
                    403,
                    'Actor is neither the assigned approver nor an active OOO delegate.',
                );
            }
        }

        return [
            'effective_approver_id' => $effectiveApprover,
            'delegation_chain' => $chain,
        ];
    }

    /**
     * Computes weighted quorum outcome (`approved` | `rejected` | `pending`).
     *
     * @param list<ApprovalBallot> $ballots
     */
    #[\NoDiscard]
    public function evaluateWeightedQuorum(array $ballots, int $quorumWeight): string
    {
        $approvedWeight = 0;
        $rejectedWeight = 0;
        $pendingWeight = 0;

        foreach ($ballots as $ballot) {
            match ($ballot->decision) {
                'approved' => $approvedWeight += $ballot->weight,
                'rejected' => $rejectedWeight += $ballot->weight,
                'abstained' => null,
                default => $pendingWeight += $ballot->weight,
            };
        }

        if ($approvedWeight >= $quorumWeight) {
            return 'approved';
        }

        if ($approvedWeight + $pendingWeight < $quorumWeight) {
            return 'rejected';
        }

        return 'pending';
    }
}
