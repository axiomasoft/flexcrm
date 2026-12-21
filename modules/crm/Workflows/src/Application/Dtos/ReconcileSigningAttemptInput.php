<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Dtos;

use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;

/**
 * Input DTO for `workflows.signing.attempts.reconcile`.
 */
final readonly class ReconcileSigningAttemptInput
{
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    public string $attemptId;
    public int $expectedVersion;
    public ?string $reason;

    public function __construct(
        string $attempt,
        int $expectedVersion,
        ?string $reason = null,
    ) {
        if (preg_match(self::UUID_PATTERN, $attempt) !== 1) {
            throw WorkflowsProblems::fromCode('invalid_reconcile_input', 422, 'attempt must be a valid UUID.');
        }
        if ($expectedVersion < 1) {
            throw WorkflowsProblems::fromCode('invalid_reconcile_input', 422, 'expectedVersion must be positive.');
        }
        if ($reason !== null) {
            $reason = trim($reason);
            if ($reason === '' || mb_strlen($reason) > 500) {
                throw WorkflowsProblems::fromCode('invalid_reconcile_input', 422, 'reason must be between 1 and 500 characters when provided.');
            }
        }

        $this->attemptId = strtolower($attempt);
        $this->expectedVersion = $expectedVersion;
        $this->reason = $reason;
    }

    /**
     * @return array<string, mixed>
     */
    public function canonicalPayload(): array
    {
        $payload = [
            'attempt' => $this->attemptId,
            'expectedVersion' => $this->expectedVersion,
        ];
        if ($this->reason !== null) {
            $payload['reason'] = $this->reason;
        }

        return $payload;
    }
}
