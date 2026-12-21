<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Infrastructure\Repositories;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Json\JcsDigest;
use FlexCrm\Modules\Workflows\Application\Dtos\PersonnelCasePreviewInput;
use FlexCrm\Modules\Workflows\Application\Dtos\PreparePersonnelCaseInput;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use Illuminate\Database\ConnectionInterface;

/**
 * Persistence and idempotency repository for `workflows.personnel_batches` and `workflows.personnel_cases`.
 *
 * Enforces:
 * - Separate company batch vs per-employee personnel cases
 * - Immutable audience snapshot digest binding (32-byte SHA-256)
 * - Idempotent batch creation and resumable per-employee case preparation by (company_id, batch_id, employee_id)
 * - Optimistic concurrency (`expectedVersion`) on draft save, draft decision, and batch stop
 * - Fail-closed visibility: employee sees only own cases; HR sees authorized batch summary without foreign document bodies
 */
final readonly class PreparePersonnelCaseRepository
{
    public const array ALLOWED_STEP_KINDS = [
        'acknowledgement',
        'approval',
        'fill',
        'signing',
        'safe_delivery',
    ];

    public function __construct(
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
    ) {}

    /**
     * Computes a deterministic closed audience snapshot reference and eligible count without creating cases.
     *
     * @param list<string> $eligibleEmployeeIds
     * @return array{eligibleCount: int, snapshotRef: string, audienceDigest: string}
     */
    public function previewAudience(
        string $companyId,
        PersonnelCasePreviewInput $input,
        array $eligibleEmployeeIds,
    ): array {
        $sorted = array_values(array_unique(array_map('strtolower', $eligibleEmployeeIds)));
        sort($sorted);

        $digestHex = $this->audienceDigestHex($companyId, $input->legalEntityRef, $input->templateRevision, $sorted);
        $snapshotRef = $this->deterministicUuidFromHex($digestHex);

        return [
            'eligibleCount' => count($sorted),
            'snapshotRef' => $snapshotRef,
            'audienceDigest' => $digestHex,
        ];
    }

    /**
     * Creates a personnel batch record idempotently and returns 202 operation metadata.
     *
     * @return array{state: string, batchRef: string, operationId: string, statusUrl: string}
     */
    public function createBatch(
        ConnectionInterface $db,
        string $companyId,
        string $actorId,
        string $idempotencyKey,
        PreparePersonnelCaseInput $input,
        ?string $expectedAudienceDigestHex = null,
    ): array {
        $orgRef = $input->legalEntityRef ?? $companyId;
        $digestHex = $expectedAudienceDigestHex ?? $this->audienceDigestHex(
            $companyId,
            $orgRef,
            $input->templateRevision,
            $input->employeeIds,
        );
        $operationId = $this->deterministicUuidFromHex(
            hash('sha256', $this->canonicalJson([
                'companyId' => strtolower($companyId),
                'idempotencyKey' => $idempotencyKey,
                'op' => 'workflows.signing.personnel.create',
            ])),
        );

        $existing = $db->table('workflows.personnel_batches')
            ->where('company_id', $companyId)
            ->where('operation_id', $operationId)
            ->first();

        if ($existing !== null) {
            $existingDigest = $this->decodeByteaHex($existing->audience_digest);
            if (
                strtolower((string) $existing->snapshot_ref) !== strtolower($input->snapshotRef)
                || strtolower((string) $existing->template_revision_id) !== strtolower($input->templateRevision)
                || $existingDigest !== strtolower($digestHex)
            ) {
                throw WorkflowsProblems::fromCode('idempotency_conflict', 409, 'Idempotency-Key already used for a different personnel batch.');
            }

            $batchRef = (string) $existing->id;
            return [
                'state' => $existing->stopped_at !== null ? 'cancel_requested' : 'queued',
                'batchRef' => $batchRef,
                'operationId' => $operationId,
                'statusUrl' => '/api/v1/processes/signing/personnel-batches/'.$batchRef,
            ];
        }

        $batchId = self::newUuidV7();
        $db->statement(
            'INSERT INTO workflows.personnel_batches
                (company_id, id, author_id, org_ref, template_revision_id, initiated_by, snapshot_ref, audience_digest, due_at, operation_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, decode(?, \'hex\'), ?, ?)',
            [
                $companyId,
                $batchId,
                $actorId,
                $orgRef,
                $input->templateRevision,
                'company',
                $input->snapshotRef,
                $digestHex,
                $input->dueAt,
                $operationId,
            ],
        );

        return [
            'state' => 'queued',
            'batchRef' => $batchId,
            'operationId' => $operationId,
            'statusUrl' => '/api/v1/processes/signing/personnel-batches/'.$batchId,
        ];
    }

    /**
     * Prepares remaining employee cases for a batch in bounded chunks.
     * Resumes cleanly by (company_id, batch_id, employee_id) and respects batch `stopped_at` fence.
     *
     * @param list<string> $employeeIds
     * @param callable(string $employeeId, string $batchId): string $instanceFactory Returns workflow instance UUID for the employee
     * @return array{batchRef: string, prepared: list<array{caseId: string, employeeId: string, instanceId: string}>, skippedExisting: int, stopped: bool}
     */
    public function prepareBatchChunk(
        ConnectionInterface $db,
        string $companyId,
        string $batchId,
        array $employeeIds,
        callable $instanceFactory,
        int $chunkLimit = 25,
    ): array {
        $batch = $db->table('workflows.personnel_batches')
            ->where('company_id', $companyId)
            ->where('id', $batchId)
            ->first();

        if ($batch === null) {
            throw WorkflowsProblems::fromCode('personnel_batch_not_found', 404, 'Personnel batch not found.');
        }

        $prepared = [];
        $skippedExisting = 0;
        $processed = 0;

        foreach ($employeeIds as $employeeId) {
            if ($processed >= $chunkLimit) {
                break;
            }

            // Re-check stop fence before preparing the next employee case.
            $stopped = $db->table('workflows.personnel_batches')
                ->where('company_id', $companyId)
                ->where('id', $batchId)
                ->whereNotNull('stopped_at')
                ->exists();
            if ($stopped) {
                return [
                    'batchRef' => $batchId,
                    'prepared' => $prepared,
                    'skippedExisting' => $skippedExisting,
                    'stopped' => true,
                ];
            }

            $existing = $db->table('workflows.personnel_cases')
                ->where('company_id', $companyId)
                ->where('batch_id', $batchId)
                ->where('employee_id', $employeeId)
                ->first();

            if ($existing !== null) {
                $skippedExisting++;
                continue;
            }

            $instanceId = $instanceFactory($employeeId, $batchId);
            $caseId = self::newUuidV7();

            $db->statement(
                'INSERT INTO workflows.personnel_cases
                    (company_id, id, batch_id, employee_id, instance_id, state)
                 VALUES (?, ?, ?, ?, ?, \'prepared\')
                 ON CONFLICT (company_id, batch_id, employee_id) DO NOTHING',
                [$companyId, $caseId, $batchId, $employeeId, $instanceId],
            );

            $row = $db->table('workflows.personnel_cases')
                ->where('company_id', $companyId)
                ->where('batch_id', $batchId)
                ->where('employee_id', $employeeId)
                ->first();

            if ($row !== null) {
                $prepared[] = [
                    'caseId' => (string) $row->id,
                    'employeeId' => (string) $row->employee_id,
                    'instanceId' => (string) $row->instance_id,
                ];
            }
            $processed++;
        }

        return [
            'batchRef' => $batchId,
            'prepared' => $prepared,
            'skippedExisting' => $skippedExisting,
            'stopped' => false,
        ];
    }

    /**
     * Saves or updates an employee's personal draft case (initiated by employee, no batch_id).
     *
     * @param array<string, mixed> $fields
     * @return array{caseRef: string, draftRef: string, state: string, version: int}
     */
    public function saveDraft(
        ConnectionInterface $db,
        string $companyId,
        string $actorId,
        string $caseId,
        string $legalEntityRef,
        string $templateRevision,
        array $fields,
        ?int $expectedVersion = null,
    ): array {
        $draftRef = $this->deterministicUuidFromHex(
            hash('sha256', $this->canonicalJson([
                'actorId' => strtolower($actorId),
                'caseId' => strtolower($caseId),
                'fields' => $fields,
                'legalEntityRef' => strtolower($legalEntityRef),
                'templateRevision' => strtolower($templateRevision),
            ])),
        );

        $existing = $db->table('workflows.personnel_cases')
            ->where('company_id', $companyId)
            ->where('id', $caseId)
            ->first();

        if ($existing === null) {
            if ($expectedVersion !== null && $expectedVersion !== 0) {
                throw WorkflowsProblems::fromCode('version_conflict', 409, 'Personnel draft version conflict.');
            }
            $db->statement(
                'INSERT INTO workflows.personnel_cases (company_id, id, employee_id, draft_ref)
                 VALUES (?, ?, ?, ?)',
                [$companyId, $caseId, $actorId, $draftRef],
            );

            return [
                'caseRef' => $caseId,
                'draftRef' => $draftRef,
                'state' => 'draft',
                'version' => 1,
            ];
        }

        if (strtolower((string) $existing->employee_id) !== strtolower($actorId)) {
            throw WorkflowsProblems::fromCode('personnel_case_not_found', 404, 'Personnel case not found.');
        }

        if ((string) $existing->state !== 'draft') {
            throw WorkflowsProblems::fromCode('draft_not_editable', 409, 'Only draft personnel cases can be edited.');
        }

        $currentVersion = (int) $existing->version;
        if ($expectedVersion !== null && $expectedVersion !== $currentVersion) {
            throw WorkflowsProblems::fromCode('version_conflict', 409, 'Personnel draft version conflict.');
        }

        $updated = $db->update(
            'UPDATE workflows.personnel_cases
                SET draft_ref = ?, version = version + 1, updated_at = pg_catalog.clock_timestamp()
              WHERE company_id = ? AND id = ? AND employee_id = ? AND state = \'draft\' AND version = ?',
            [$draftRef, $companyId, $caseId, $actorId, $currentVersion],
        );

        if ($updated !== 1) {
            throw WorkflowsProblems::fromCode('version_conflict', 409, 'Personnel draft version conflict.');
        }

        return [
            'caseRef' => $caseId,
            'draftRef' => $draftRef,
            'state' => 'draft',
            'version' => $currentVersion + 1,
        ];
    }

    /**
     * Confirms or cancels an employee's personal draft.
     * Cancel transitions draft -> cancelled; confirm records intent to start an addressed workflow
     * (never marks signing complete).
     *
     * @return array{caseRef: string, state: string, version: int}
     */
    public function decideDraft(
        ConnectionInterface $db,
        string $companyId,
        string $actorId,
        string $caseId,
        string $decision,
        int $expectedVersion,
    ): array {
        if (!in_array($decision, ['confirm', 'cancel'], true)) {
            throw WorkflowsProblems::fromCode('invalid_decision', 422, 'decision must be confirm or cancel.');
        }

        $existing = $db->table('workflows.personnel_cases')
            ->where('company_id', $companyId)
            ->where('id', $caseId)
            ->first();

        if ($existing === null || strtolower((string) $existing->employee_id) !== strtolower($actorId)) {
            throw WorkflowsProblems::fromCode('personnel_case_not_found', 404, 'Personnel case not found.');
        }

        if ((string) $existing->state !== 'draft') {
            throw WorkflowsProblems::fromCode('draft_already_decided', 409, 'Personnel draft has already been decided.');
        }

        if ((int) $existing->version !== $expectedVersion) {
            throw WorkflowsProblems::fromCode('version_conflict', 409, 'Personnel draft version conflict.');
        }

        $targetState = $decision === 'cancel' ? 'cancelled' : 'draft';
        $updated = $db->update(
            'UPDATE workflows.personnel_cases
                SET state = ?, version = version + 1, updated_at = pg_catalog.clock_timestamp()
              WHERE company_id = ? AND id = ? AND employee_id = ? AND state = \'draft\' AND version = ?',
            [$targetState, $companyId, $caseId, $actorId, $expectedVersion],
        );

        if ($updated !== 1) {
            throw WorkflowsProblems::fromCode('version_conflict', 409, 'Personnel draft version conflict.');
        }

        return [
            'caseRef' => $caseId,
            'state' => $decision === 'cancel' ? 'cancelled' : 'confirmed_for_workflow',
            'version' => $expectedVersion + 1,
        ];
    }

    /**
     * Stops remaining unstarted items in a personnel batch without cancelling already prepared cases.
     *
     * @return array{batchRef: string, state: string, version: int}
     */
    public function stopBatch(
        ConnectionInterface $db,
        string $companyId,
        string $batchId,
        int $expectedVersion,
    ): array {
        $batch = $db->table('workflows.personnel_batches')
            ->where('company_id', $companyId)
            ->where('id', $batchId)
            ->first();

        if ($batch === null) {
            throw WorkflowsProblems::fromCode('personnel_batch_not_found', 404, 'Personnel batch not found.');
        }

        if ((int) $batch->version !== $expectedVersion) {
            throw WorkflowsProblems::fromCode('version_conflict', 409, 'Personnel batch version conflict.');
        }

        if ($batch->stopped_at !== null) {
            return [
                'batchRef' => $batchId,
                'state' => 'cancel_requested',
                'version' => (int) $batch->version,
            ];
        }

        $updated = $db->update(
            'UPDATE workflows.personnel_batches
                SET stopped_at = pg_catalog.clock_timestamp(), version = version + 1, updated_at = pg_catalog.clock_timestamp()
              WHERE company_id = ? AND id = ? AND stopped_at IS NULL AND version = ?',
            [$companyId, $batchId, $expectedVersion],
        );

        if ($updated !== 1) {
            throw WorkflowsProblems::fromCode('version_conflict', 409, 'Personnel batch version conflict.');
        }

        return [
            'batchRef' => $batchId,
            'state' => 'cancel_requested',
            'version' => $expectedVersion + 1,
        ];
    }

    /**
     * Reads a single personnel case. Returns 404 for foreign cases; never exposes documentBody.
     *
     * @return array{id: string, employeeId: string, batchRef: ?string, instanceId: ?string, draftRef: ?string, state: string, version: int, availableActions: list<string>}
     */
    public function readCase(
        ConnectionInterface $db,
        string $companyId,
        string $actorId,
        string $caseId,
        bool $canManageBatch = false,
    ): array {
        $row = $db->table('workflows.personnel_cases')
            ->where('company_id', $companyId)
            ->where('id', $caseId)
            ->first();

        if ($row === null) {
            throw WorkflowsProblems::fromCode('personnel_case_not_found', 404, 'Personnel case not found.');
        }

        $isOwner = strtolower((string) $row->employee_id) === strtolower($actorId);
        if (!$isOwner && !$canManageBatch) {
            throw WorkflowsProblems::fromCode('personnel_case_not_found', 404, 'Personnel case not found.');
        }

        $actions = ['read'];
        if ($isOwner && (string) $row->state === 'draft') {
            $actions[] = 'save_draft';
            $actions[] = 'confirm_draft';
            $actions[] = 'cancel_draft';
        }

        return [
            'id' => (string) $row->id,
            'employeeId' => (string) $row->employee_id,
            'batchRef' => $row->batch_id !== null ? (string) $row->batch_id : null,
            'instanceId' => $row->instance_id !== null ? (string) $row->instance_id : null,
            'draftRef' => $row->draft_ref !== null ? (string) $row->draft_ref : null,
            'state' => (string) $row->state,
            'version' => (int) $row->version,
            'availableActions' => $actions,
        ];
    }

    /**
     * Lists personnel cases with explicit scope (`own` or `batch`) ordered by created_at DESC, id DESC.
     *
     * @return array{items: list<array<string, mixed>>, nextCursor: ?string}
     */
    public function listCases(
        ConnectionInterface $db,
        string $companyId,
        string $actorId,
        string $scope,
        ?string $batchRef = null,
        ?string $status = null,
        int $limit = 25,
    ): array {
        $limit = max(1, min(100, $limit));
        $query = $db->table('workflows.personnel_cases')
            ->where('company_id', $companyId);

        if ($scope === 'own') {
            $query->where('employee_id', $actorId);
        } elseif ($batchRef !== null) {
            $query->where('batch_id', $batchRef);
        } else {
            $query->where('employee_id', $actorId);
        }

        if ($status !== null && $status !== '') {
            $query->where('state', $status);
        }

        $rows = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'id' => (string) $row->id,
                'employeeId' => (string) $row->employee_id,
                'batchRef' => $row->batch_id !== null ? (string) $row->batch_id : null,
                'state' => (string) $row->state,
                'version' => (int) $row->version,
            ];
        }

        return [
            'items' => $items,
            'nextCursor' => null,
        ];
    }

    /**
     * Reads batch status and aggregate counts without exposing foreign document contents.
     *
     * @return array{batchRef: string, operationId: string, state: string, version: int, dueAt: ?string, counts: array<string, int>}
     */
    public function readBatch(
        ConnectionInterface $db,
        string $companyId,
        string $batchId,
    ): array {
        $batch = $db->table('workflows.personnel_batches')
            ->where('company_id', $companyId)
            ->where('id', $batchId)
            ->first();

        if ($batch === null) {
            throw WorkflowsProblems::fromCode('personnel_batch_not_found', 404, 'Personnel batch not found.');
        }

        // Bind authorized batch GUC locally inside a transaction so runtime RLS allows reading aggregate counts for this batch.
        $counts = [
            'prepared' => 0,
            'approval' => 0,
            'signing' => 0,
            'complete' => 0,
            'refused' => 0,
            'cancelled' => 0,
        ];
        $rows = $db->transaction(static function (ConnectionInterface $tx) use ($companyId, $batchId): array {
            $tx->select('SELECT set_config(\'workflows.authorized_personnel_batch_id\', ?, true)', [$batchId]);

            return $tx->select(
                'SELECT state, count(*)::int AS cnt
                   FROM workflows.personnel_cases
                  WHERE company_id = ? AND batch_id = ?
                  GROUP BY state',
                [$companyId, $batchId],
            );
        });
        foreach ($rows as $r) {
            $state = (string) $r->state;
            $counts[$state] = (int) $r->cnt;
        }

        return [
            'batchRef' => $batchId,
            'operationId' => (string) $batch->operation_id,
            'state' => $batch->stopped_at !== null ? 'cancel_requested' : 'running',
            'version' => (int) $batch->version,
            'dueAt' => $batch->due_at !== null ? (string) $batch->due_at : null,
            'counts' => $counts,
        ];
    }

    /**
     * @param list<string> $employeeIds
     */
    public function audienceDigestHex(
        string $companyId,
        string $legalEntityRef,
        string $templateRevision,
        array $employeeIds,
    ): string {
        $sorted = array_values(array_unique(array_map('strtolower', $employeeIds)));
        sort($sorted);

        return hash('sha256', $this->canonicalJson([
            'companyId' => strtolower($companyId),
            'employeeIds' => $sorted,
            'legalEntityRef' => strtolower($legalEntityRef),
            'templateRevision' => strtolower($templateRevision),
        ]));
    }

    /** @param array<string, mixed> $payload */
    private function canonicalJson(array $payload): string
    {
        return $this->jcs->canonicalize(json_encode($payload, JSON_THROW_ON_ERROR));
    }

    public static function newUuidV7(): string
    {
        $ms = (int) floor(microtime(true) * 1000);
        $bytes = random_bytes(16);
        $bytes[0] = chr(($ms >> 40) & 0xff);
        $bytes[1] = chr(($ms >> 32) & 0xff);
        $bytes[2] = chr(($ms >> 24) & 0xff);
        $bytes[3] = chr(($ms >> 16) & 0xff);
        $bytes[4] = chr(($ms >> 8) & 0xff);
        $bytes[5] = chr($ms & 0xff);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x70);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12),
        );
    }

    private function deterministicUuidFromHex(string $hex64): string
    {
        $h = substr(strtolower($hex64), 0, 32);
        return sprintf(
            '%s-%s-7%s-8%s-%s',
            substr($h, 0, 8),
            substr($h, 8, 4),
            substr($h, 13, 3),
            substr($h, 17, 3),
            substr($h, 20, 12),
        );
    }

    private function decodeByteaHex(mixed $raw): string
    {
        if (is_resource($raw)) {
            $raw = stream_get_contents($raw);
        }
        $str = (string) $raw;
        if (str_starts_with($str, '\\x')) {
            return strtolower(substr($str, 2));
        }

        return strtolower(bin2hex($str));
    }
}
