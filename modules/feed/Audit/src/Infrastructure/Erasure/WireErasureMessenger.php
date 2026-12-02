<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Erasure;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Wire\Client\{WireClient, WireDeadlineBudget};
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\{WireOperation, WireOutcome};
use FlexCrm\Modules\Audit\Application\Erasure\ErasureCellReceipt;
use Ramsey\Uuid\Uuid;

final readonly class WireErasureMessenger
{
    public const string PURGE_PATH = '/internal/v1/messenger/erasure/purge-subject';
    public const string PURGE_OPERATION = 'messenger.erasure.purge_subject';
    public const string STATUS_PATH_PREFIX = '/internal/v1/messenger/erasure/';
    public const string STATUS_OPERATION = 'messenger.erasure.get_status';

    public function __construct(private WireClient $client) {}

    public function reconcile(WireContext $identity, array $job): ErasureCellReceipt
    {
        $filesStatus = $job['cell_receipts_json']['files']['status'] ?? null;
        $filesTerminal = in_array($filesStatus, ['completed', 'legally_held'], true);
        $previous = $job['cell_receipts_json']['messenger']['operation_id'] ?? null;
        $prevStatus = $job['cell_receipts_json']['messenger']['status'] ?? null;

        if ($previous === null || ($prevStatus === 'accepted' && $filesTerminal)) {
            if ($previous !== null && !Uuid::isValid($previous)) {
                throw new DomainProblem(ProblemCategory::Unavailable, 'audit.messenger_erasure_invalid_receipt', 'Messenger erasure receipt is invalid.');
            }
            $operation = new WireOperation(self::PURGE_OPERATION, 'POST', self::PURGE_PATH);
            $idempotencyKey = $previous === null ? $job['id'] : $job['id'].':attachments';
            $payload = [
                'erasure_job_id' => $job['id'],
                'subject_id' => $job['subject_id'],
                'subject_type' => $job['subject_type'],
                'erasure_mode' => $job['erasure_mode'],
                'held_artifacts' => $filesTerminal ? ($job['held_artifacts'] ?? []) : [],
                'files_terminal' => $filesTerminal,
            ];
        } else {
            if (!Uuid::isValid($previous)) {
                throw new DomainProblem(ProblemCategory::Unavailable, 'audit.messenger_erasure_invalid_receipt', 'Messenger erasure receipt is invalid.');
            }
            $operation = new WireOperation(
                self::STATUS_OPERATION,
                'GET',
                self::STATUS_PATH_PREFIX.$previous,
                mutation: false,
            );
            $idempotencyKey = null;
            $payload = (object) [];
        }

        $result = $this->client->call(
            $operation,
            $identity,
            $job['id'],
            $idempotencyKey,
            json_encode($payload, JSON_THROW_ON_ERROR),
            budget: WireDeadlineBudget::start(WireDeadlineBudget::CALLER_MIN_MS + 100),
        )->result;

        if ($result->outcome !== WireOutcome::Applied || !in_array($result->status, [200, 202], true)) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'audit.messenger_erasure_unavailable', 'Messenger erasure service is unavailable.');
        }

        $data = $result->data;
        $id = $data->erasure_job_id ?? $data->erasure_id ?? null;
        $status = $result->status === 202 ? 'accepted' : 'completed';
        if ($previous !== null && ($data->status ?? null) === 'accepted') {
            $status = 'accepted';
        }
        if (!is_string($id) || !Uuid::isValid($id)
            || ($previous !== null && $id !== $previous)
            || ($data->status ?? $status) !== $status) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'audit.messenger_erasure_invalid_receipt', 'Messenger erasure receipt is invalid.');
        }

        return new ErasureCellReceipt($id, $status);
    }
}
