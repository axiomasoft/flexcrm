<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Erasure;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Wire\Client\{WireClient, WireDeadlineBudget};
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\{WireOperation, WireOutcome};
use FlexCrm\Modules\Audit\Application\Erasure\ErasureCellReceipt;
use Ramsey\Uuid\Uuid;

final readonly class WireKnowKitSubjectPurge
{
    public const string PATH = '/internal/v1/knowkit/erasure/purge-subject';
    public const string OPERATION = 'ai.knowkit.purge_subject';

    public function __construct(private WireClient $client) {}

    public function purge(WireContext $identity, string $operation, string $jobId, string $subjectHmac, array $sourceRefs): ErasureCellReceipt
    {
        if (!Uuid::isValid($jobId) || !Uuid::isValid($operation)
            || preg_match('/\A[a-f0-9]{64}\z/', $subjectHmac) !== 1 || !array_is_list($sourceRefs)
            || count($sourceRefs) > 500) {
            throw new \InvalidArgumentException('Malformed KnowKit erasure request.');
        }
        foreach ($sourceRefs as $source) {
            if (!is_string($source) || preg_match('/\A[A-Za-z0-9_.:\/-]{1,192}\z/', $source) !== 1) {
                throw new \InvalidArgumentException('Malformed KnowKit erasure source reference.');
            }
        }
        $receipt = $this->client->call(new WireOperation(self::OPERATION, 'POST', self::PATH), $identity,
            $operation, $operation, json_encode([
                'erasure_job_id' => $jobId,
                'subject_erasure_hmac' => $subjectHmac,
                'source_refs' => $sourceRefs,
            ], JSON_THROW_ON_ERROR), budget: WireDeadlineBudget::start(WireDeadlineBudget::CALLER_MIN_MS + 100));
        $result = $receipt->result;
        if ($result->outcome !== WireOutcome::Applied || !in_array($result->status, [200, 202], true)) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'audit.knowkit_erasure_unavailable', 'KnowKit erasure service is unavailable.');
        }
        $data = $result->data;
        if (!is_string($data->erasure_op_id ?? null) || !Uuid::isValid($data->erasure_op_id)
            || ($data->status ?? null) !== ($result->status === 202 ? 'accepted' : 'completed')
            || !is_int($data->purged_chunk_count ?? null) || $data->purged_chunk_count < 0
            || !is_int($data->purged_pii_rows ?? null) || $data->purged_pii_rows < 0) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'audit.knowkit_erasure_invalid_receipt', 'KnowKit erasure receipt is invalid.');
        }

        return new ErasureCellReceipt($data->erasure_op_id, $data->status);
    }
}
