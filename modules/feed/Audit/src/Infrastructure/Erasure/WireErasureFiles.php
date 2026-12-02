<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Erasure;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Wire\Client\{WireClient, WireDeadlineBudget};
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\{WireOperation, WireOutcome};
use FlexCrm\Modules\Audit\Application\Erasure\ErasureCellReceipt;
use Ramsey\Uuid\Uuid;

final readonly class WireErasureFiles
{
    public function __construct(private WireClient $client) {}

    public function reconcile(WireContext $identity, array $job): ErasureCellReceipt
    {
        $previous = $job['cell_receipts_json']['files']['operation_id'] ?? null;
        if ($previous === null) {
            $operation = new WireOperation('files.nodes.request_erasure', 'POST', '/internal/v1/files/nodes/request-erasure');
            $payload = ['subject_id' => $job['subject_id'], 'subject_type' => $job['subject_type'], 'erasure_job_id' => $job['id']];
        } else {
            if (!Uuid::isValid($previous)) {
                throw new DomainProblem(ProblemCategory::Unavailable, 'audit.files_erasure_invalid_receipt', 'Files erasure receipt is invalid.');
            }
            $operation = new WireOperation('files.nodes.get_erasure_status', 'GET',
                '/internal/v1/files/nodes/erasure/'.$previous, mutation: false);
            $payload = (object) [];
        }
        $result = $this->client->call($operation, $identity, $job['id'], $previous === null ? $job['id'] : null,
            json_encode($payload, JSON_THROW_ON_ERROR), budget: WireDeadlineBudget::start(WireDeadlineBudget::CALLER_MIN_MS + 100))->result;

        if ($result->outcome === WireOutcome::NotApplied && $result->status === 423
            && ($result->problem->code ?? null) === 'legal_hold_active') {
            $data = $result->problem;
            $status = 'legally_held';
        } elseif ($result->outcome === WireOutcome::Applied && in_array($result->status, [200, 202], true)) {
            $data = $result->data;
            $status = $result->status === 202 ? 'accepted' : 'completed';
            if ($previous !== null && in_array($data->status ?? null, ['accepted', 'legally_held'], true)) {
                $status = $data->status;
            }
        } else {
            throw new DomainProblem(ProblemCategory::Unavailable, 'audit.files_erasure_unavailable', 'Files erasure service is unavailable.');
        }

        $id = $data->erasure_id ?? null;
        if (!is_string($id) || ($previous !== null && $id !== $previous) || ($data->status ?? $status) !== $status) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'audit.files_erasure_invalid_receipt', 'Files erasure receipt is invalid.');
        }
        $holds = $data->held_artifacts ?? [];
        if (!is_array($holds)) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'audit.files_erasure_invalid_receipt', 'Files erasure receipt holds are invalid.');
        }

        return new ErasureCellReceipt($id, $status, array_map(static fn (object $hold): array => (array) $hold, $holds));
    }
}
