<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Domain\Entities;

use InvalidArgumentException;

/**
 * Weighted approval ballot (`workflows.approval_ballots`).
 */
final class ApprovalBallot
{
    public function __construct(
        public readonly string $id,
        public readonly string $companyId,
        public readonly string $executionId,
        public readonly string $stepKey,
        public readonly string $requesterUserId,
        public readonly string $approverUserId,
        public readonly ?string $delegatedFromId = null,
        public readonly int $weight = 1,
        public ?string $decision = null,
        public ?string $comment = null,
        public ?string $decidedAtIso = null,
    ) {
        if ($this->weight < 1) {
            throw new InvalidArgumentException('ApprovalBallot weight must be >= 1.');
        }
    }

    public function decide(string $decision, ?string $comment, string $decidedAtIso): void
    {
        if (! in_array($decision, ['approved', 'rejected', 'abstained'], true)) {
            throw new InvalidArgumentException(sprintf('Unsupported ballot decision "%s".', $decision));
        }

        $this->decision = $decision;
        $this->comment = $comment;
        $this->decidedAtIso = $decidedAtIso;
    }
}
