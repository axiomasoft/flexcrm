<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Erasure;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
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
        $files = $job['cell_receipts_json']['files'] ?? null;
        $filesReceipt = $files === null ? null : new ErasureCellReceipt(
            $files['operation_id'], $files['status'], $files['holds'] ?? $job['held_artifacts'] ?? [],
        );
        $filesTerminal = $filesReceipt?->terminal() ?? false;
        $savedHolds = $job['held_artifacts'] ?? [];
        if ($filesReceipt !== null && $filesTerminal && $savedHolds !== []) {
            $json = new JcsCanonicalizer();
            if ($json->canonicalizeValue($savedHolds) !== $json->canonicalizeValue($filesReceipt->holds)) {
                throw new DomainProblem(ProblemCategory::Unavailable, 'audit.files_erasure_invalid_receipt', 'Stored Files erasure holds disagree.');
            }
        }
        $previous = $job['cell_receipts_json']['messenger']['operation_id'] ?? null;
        $prevStatus = $job['cell_receipts_json']['messenger']['status'] ?? null;
        if ($previous !== null && (!is_string($previous) || !Uuid::isValid($previous))) {
            throw self::invalidReceipt();
        }

        if ($previous === null || ($prevStatus === 'accepted' && $filesTerminal)) {
            $operation = new WireOperation(self::PURGE_OPERATION, 'POST', self::PURGE_PATH);
            $idempotencyKey = $previous === null ? $job['id'] : $job['id'].':attachments';
            $payload = [
                'erasure_job_id' => $job['id'],
                'subject_id' => $job['subject_id'],
                'subject_type' => $job['subject_type'],
                'erasure_mode' => $job['erasure_mode'],
                'held_artifacts' => $filesReceipt?->holds ?? [],
                'files_terminal' => $filesTerminal,
            ];
        } else {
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
        if ($data === null) {
            throw self::invalidReceipt();
        }
        if (property_exists($data, 'operation_id')) {
            $id = $data->operation_id;
            $spaces = $data->spaces_checked ?? null;
            if (($data->cell ?? null) !== 'messenger' || !is_array($spaces) || !array_is_list($spaces)
                || !array_all($spaces, static fn (mixed $space): bool => is_string($space))) {
                throw self::invalidReceipt();
            }
        } else {
            $id = $data->erasure_job_id ?? $data->erasure_id ?? null;
        }
        if (!is_string($id) || !Uuid::isValid($id)
            || ($previous !== null && $id !== $previous)
            || (property_exists($data, 'erasure_job_id') && $data->erasure_job_id !== $job['id'])) {
            throw self::invalidReceipt();
        }

        $status = match ($data->status ?? null) {
            'running', 'accepted' => 'accepted',
            'completed' => $result->status === 200 ? 'completed' : throw self::invalidReceipt(),
            default => throw self::invalidReceipt(),
        };

        return new ErasureCellReceipt($id, $status);
    }

    private static function invalidReceipt(): DomainProblem
    {
        return new DomainProblem(ProblemCategory::Unavailable, 'audit.messenger_erasure_invalid_receipt', 'Messenger erasure receipt is invalid.');
    }
}
