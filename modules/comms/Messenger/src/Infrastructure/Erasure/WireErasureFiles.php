<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Erasure;

use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\{WireOperation, WireOutcome};
use FlexCrm\Modules\Messenger\Application\Erasure\ErasureCellReceipt;
use FlexCrm\Modules\Messenger\Domain\MessengerProblem;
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
                throw new MessengerProblem(503, 'files_erasure_invalid_receipt');
            }
            $operation = new WireOperation('files.nodes.get_erasure_status', 'GET',
                '/internal/v1/files/nodes/erasure/'.$previous, mutation: false);
            $payload = (object) [];
        }
        $result = $this->client->call($operation, $identity, $job['id'], $previous === null ? $job['id'] : null,
            json_encode($payload, JSON_THROW_ON_ERROR))->result;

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
            throw new MessengerProblem(503, 'files_erasure_unavailable');
        }

        $id = $data->erasure_id ?? null;
        if (!is_string($id) || ($previous !== null && $id !== $previous) || ($data->status ?? $status) !== $status) {
            throw new MessengerProblem(503, 'files_erasure_invalid_receipt');
        }
        $holds = $data->held_artifacts ?? [];
        if (!is_array($holds)) {
            throw new MessengerProblem(503, 'files_erasure_invalid_receipt');
        }

        return new ErasureCellReceipt($id, $status, array_map(static fn (object $hold): array => (array) $hold, $holds));
    }
}
