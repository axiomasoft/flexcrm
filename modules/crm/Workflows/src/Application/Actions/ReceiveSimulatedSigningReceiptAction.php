<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Modules\Workflows\Infrastructure\Repositories\ReconcileSigningAttemptRepository;
use Illuminate\Database\ConnectionInterface;

/**
 * Validates and persists a signed simulator receipt callback in Workflows (`workflows.signing.simulator.receipts`).
 *
 * Positive (`succeeded`) receipts are persisted as `verifying` and handed off to Files (`files.signing.evidence.record`)
 * outside the DB transaction (S04/S05). Party state is NEVER advanced directly by this action.
 */
final readonly class ReceiveSimulatedSigningReceiptAction
{
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';
    private const string SHA256_PATTERN = '/\A[0-9a-f]{64}\z/';
    private const array ALLOWED_STATUSES = ['succeeded', 'refused', 'expired', 'cancelled'];

    public function __construct(
        private ReconcileSigningAttemptRepository $repository,
    ) {}

    /**
     * @param array<string, mixed> $rawPayload
     * @return array{
     *     receiptRef: string,
     *     attemptRef: string,
     *     envelopeRef: string,
     *     partyId: string,
     *     operationId: string,
     *     attemptState: string,
     *     replayed: bool,
     *     requiresFilesEvidence: bool,
     *     conflict: bool
     * }
     */
    #[\NoDiscard]
    public function handle(ConnectionInterface $db, string $companyId, array $rawPayload): array
    {
        $validated = self::validate($rawPayload);

        return $this->repository->recordSimulatedReceipt($db, $companyId, $validated);
    }

    /**
     * @param array<string, mixed> $input
     * @return array{
     *     receiptRef: string,
     *     attemptRef: string,
     *     status: 'succeeded'|'refused'|'expired'|'cancelled',
     *     profileVersion: int,
     *     occurredAt: string,
     *     sourceDigest: string,
     *     artifactRef?: array{nodeId: string, revisionId: string},
     *     artifactDigest?: string
     * }
     */
    public static function validate(array $input): array
    {
        $allowed = ['receiptRef', 'attemptRef', 'status', 'profileVersion', 'occurredAt', 'sourceDigest', 'artifactRef', 'artifactDigest'];
        if (array_diff(array_keys($input), $allowed) !== []) {
            throw WorkflowsProblems::fromCode('invalid_simulator_receipt', 422, 'Unexpected fields in simulator receipt.');
        }

        $receiptRef = $input['receiptRef'] ?? null;
        $attemptRef = $input['attemptRef'] ?? null;
        $status = $input['status'] ?? null;
        $profileVersion = $input['profileVersion'] ?? null;
        $occurredAt = $input['occurredAt'] ?? null;
        $sourceDigest = $input['sourceDigest'] ?? null;

        if (!is_string($receiptRef) || preg_match(self::UUID_PATTERN, $receiptRef) !== 1
            || !is_string($attemptRef) || preg_match(self::UUID_PATTERN, $attemptRef) !== 1
            || !is_string($status) || !in_array($status, self::ALLOWED_STATUSES, true)
            || !is_int($profileVersion) || $profileVersion < 1
            || !is_string($occurredAt) || strtotime($occurredAt) === false
            || !is_string($sourceDigest) || preg_match(self::SHA256_PATTERN, strtolower($sourceDigest)) !== 1) {
            throw WorkflowsProblems::fromCode('invalid_simulator_receipt', 422, 'Invalid simulator receipt fields.');
        }

        $normalized = [
            'receiptRef' => strtolower($receiptRef),
            'attemptRef' => strtolower($attemptRef),
            'status' => $status,
            'profileVersion' => $profileVersion,
            'occurredAt' => $occurredAt,
            'sourceDigest' => strtolower($sourceDigest),
        ];

        if ($status === 'succeeded') {
            $artifactRef = is_object($input['artifactRef'] ?? null) ? (array) $input['artifactRef'] : ($input['artifactRef'] ?? null);
            $artifactDigest = $input['artifactDigest'] ?? null;

            if (!is_array($artifactRef)
                || array_diff(array_keys($artifactRef), ['nodeId', 'revisionId']) !== []
                || !is_string($artifactRef['nodeId'] ?? null) || preg_match(self::UUID_PATTERN, $artifactRef['nodeId']) !== 1
                || !is_string($artifactRef['revisionId'] ?? null) || preg_match(self::UUID_PATTERN, $artifactRef['revisionId']) !== 1
                || !is_string($artifactDigest) || preg_match(self::SHA256_PATTERN, strtolower($artifactDigest)) !== 1) {
                throw WorkflowsProblems::fromCode('invalid_simulator_receipt', 422, 'Succeeded simulator receipt requires valid artifactRef and artifactDigest.');
            }

            $normalized['artifactRef'] = [
                'nodeId' => strtolower($artifactRef['nodeId']),
                'revisionId' => strtolower($artifactRef['revisionId']),
            ];
            $normalized['artifactDigest'] = strtolower($artifactDigest);
        }

        return $normalized;
    }
}
