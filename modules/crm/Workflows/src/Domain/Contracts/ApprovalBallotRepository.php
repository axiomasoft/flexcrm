<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Domain\Contracts;

use FlexCrm\Modules\Workflows\Domain\Entities\ApprovalBallot;

/**
 * Repository for weighted approval ballots (`workflows.approval_ballots`).
 */
interface ApprovalBallotRepository
{
    public function findById(string $companyId, string $ballotId): ?ApprovalBallot;

    /**
     * @return list<ApprovalBallot>
     */
    public function listByExecutionStep(string $companyId, string $executionId, string $stepKey): array;

    /**
     * @return list<ApprovalBallot>
     */
    public function listPendingForApprover(string $companyId, string $approverUserId, int $limit = 50): array;

    public function save(ApprovalBallot $ballot): ApprovalBallot;
}
