<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Erasure;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Wire\Client\{WireClient, WireDeadlineBudget};
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\{WireOperation, WireOutcome};
use FlexCrm\Modules\Audit\Application\Erasure\ErasureCellReceipt;
use Ramsey\Uuid\Uuid;
use stdClass;
use UnexpectedValueException;

final readonly class WireErasureFiles
{
    public function __construct(private WireClient $client) {}

    public function reconcile(WireContext $identity, array $job): ErasureCellReceipt
    {
        $previous = $job['cell_receipts_json']['files']['operation_id'] ?? null;
        if ($previous !== null && (!is_string($previous) || !Uuid::isValid($previous))) {
            throw self::invalidReceipt();
        }
        if ($previous === null) {
            $operation = new WireOperation('files.nodes.request_erasure', 'POST', '/internal/v1/files/nodes/request-erasure');
            $payload = ['subject_id' => $job['subject_id'], 'subject_type' => $job['subject_type'], 'erasure_job_id' => $job['id']];
        } else {
            $operation = new WireOperation('files.nodes.get_erasure_status', 'GET',
                '/internal/v1/files/nodes/erasure/'.$previous, mutation: false);
            $payload = (object) [];
        }
        $result = $this->client->call($operation, $identity, $job['id'], $previous === null ? $job['id'] : null,
            json_encode($payload, JSON_THROW_ON_ERROR), budget: WireDeadlineBudget::start(WireDeadlineBudget::CALLER_MIN_MS + 100))->result;

        if ($result->outcome === WireOutcome::NotApplied && $result->status === 423
            && ($result->problem->error_code ?? $result->problem->code ?? null) === 'legal_hold_active') {
            $data = $result->problem;
            if (($data->code ?? 'legal_hold_active') !== 'legal_hold_active') {
                throw self::invalidReceipt();
            }
            // Wire problems use status for the HTTP code. The problem code supplies the disposition.
            $status = 'legally_held';
        } elseif ($result->outcome === WireOutcome::Applied) {
            $data = $result->data;
            $status = $data->status ?? null;
            $allowed = match (true) {
                $previous !== null && $result->status === 200 => ['accepted', 'completed', 'legally_held'],
                $previous === null && $result->status === 200 => ['completed'],
                $previous === null && $result->status === 202 => ['accepted'],
                default => [],
            };
            if (!in_array($status, $allowed, true)) {
                throw self::invalidReceipt();
            }
            if ($previous === null && $status === 'completed' && !self::validTimestamp($data->purged_at ?? null)) {
                throw self::invalidReceipt();
            }
        } else {
            throw new DomainProblem(ProblemCategory::Unavailable, 'audit.files_erasure_unavailable', 'Files erasure service is unavailable.');
        }

        if ($data === null) {
            throw self::invalidReceipt();
        }
        $id = $data->erasure_id ?? null;
        if (!is_string($id) || !Uuid::isValid($id) || ($previous !== null && $id !== $previous)) {
            throw self::invalidReceipt();
        }
        $holds = property_exists($data, 'held_artifacts') ? $data->held_artifacts : [];
        if (!is_array($holds) || !array_is_list($holds)
            || !array_all($holds, static fn (mixed $hold): bool => $hold instanceof stdClass)) {
            throw self::invalidReceipt();
        }

        try {
            return new ErasureCellReceipt($id, $status, array_map(static fn (stdClass $hold): array => (array) $hold, $holds));
        } catch (UnexpectedValueException) {
            throw self::invalidReceipt();
        }
    }

    private static function validTimestamp(mixed $value): bool
    {
        if (!is_string($value) || preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]+)?(?:Z|[+-](?:[01][0-9]|2[0-3]):[0-5][0-9])\z/i', $value) !== 1) {
            return false;
        }
        $parts = date_parse($value);

        return $parts['warning_count'] === 0 && $parts['error_count'] === 0;
    }

    private static function invalidReceipt(): DomainProblem
    {
        return new DomainProblem(ProblemCategory::Unavailable, 'audit.files_erasure_invalid_receipt', 'Files erasure receipt is invalid.');
    }
}
