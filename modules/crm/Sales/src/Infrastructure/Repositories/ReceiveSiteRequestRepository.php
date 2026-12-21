<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Repositories;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Sales\Application\Dtos\ReceiveSiteRequestInput;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * Persists site-originated requests into Sales using pre-allocated request UUIDs,
 * the existing Sales idempotency journal, and post-TTL reconciliation by (requestId, sourceRef).
 */
final readonly class ReceiveSiteRequestRepository
{
    private const string COMMAND_SCOPE = 'sales.site_request.receive';

    public function __construct(private ?ConnectionInterface $db = null) {}

    /**
     * @return array{
     *   requestId: string,
     *   pipelineId: string,
     *   stageId: string,
     *   status: string,
     *   sourceRef: string,
     *   replayed: bool,
     *   duplicateAction: string
     * }
     */
    public function persist(ReceiveSiteRequestInput $input, ?ConnectionInterface $connection = null): array
    {
        $db = $connection ?? $this->db ?? DB::connection('tenant');
        $inputHash = $input->canonicalInputHash();
        $idempotencyKey = 'site-intake:'.strtolower($input->operationId);

        return $db->transaction(function () use ($db, $input, $inputHash, $idempotencyKey): array {
            [$requestsTable, $idempotencyTable, $pipelinesTable, $stagesTable] = $this->resolveTables($db);

            // 1. Purge expired idempotency key if present
            $db->delete(
                "DELETE FROM {$idempotencyTable} WHERE company_id = ?::uuid AND command_scope = ? AND idempotency_key = ? AND expires_at <= pg_catalog.clock_timestamp()",
                [$input->companyId, self::COMMAND_SCOPE, $idempotencyKey],
            );

            // 2. Check active idempotency journal
            $existingKey = $db->selectOne(
                "SELECT input_hash, http_status, response_payload FROM {$idempotencyTable}"
                .' WHERE company_id = ?::uuid AND command_scope = ? AND idempotency_key = ? FOR UPDATE',
                [$input->companyId, self::COMMAND_SCOPE, $idempotencyKey],
            );

            if ($existingKey !== null) {
                if ((string) $existingKey->input_hash !== $inputHash) {
                    throw new DomainProblem(
                        ProblemCategory::Conflict,
                        'sales.idempotency_key_conflict',
                        'Site intake operationId was reused with a different payload.',
                    );
                }
                $decoded = json_decode((string) $existingKey->response_payload, true, 16, JSON_THROW_ON_ERROR);
                if (is_array($decoded) && isset($decoded['requestId'])) {
                    $decoded['replayed'] = true;

                    return $decoded;
                }
            }

            // 3. Post-TTL reconciliation: check existing request by pre-allocated UUID & sourceRef
            $existingRequest = $db->selectOne(
                "SELECT id, pipeline_id, stage_id, status, intake_channel, subject, custom_fields FROM {$requestsTable}"
                .' WHERE company_id = ?::uuid AND id = ?::uuid',
                [$input->companyId, $input->requestId],
            );

            if ($existingRequest !== null) {
                $customFields = is_string($existingRequest->custom_fields)
                    ? json_decode($existingRequest->custom_fields, true, 16, JSON_THROW_ON_ERROR)
                    : [];
                $storedSourceRef = is_array($customFields) ? ($customFields['_source_ref'] ?? null) : null;
                if ($storedSourceRef !== null && $storedSourceRef !== $input->sourceRef) {
                    throw new DomainProblem(
                        ProblemCategory::Conflict,
                        'sales.request_source_conflict',
                        'Pre-allocated request UUID belongs to a different sourceRef.',
                    );
                }

                $reconciled = [
                    'requestId' => (string) $existingRequest->id,
                    'pipelineId' => (string) $existingRequest->pipeline_id,
                    'stageId' => (string) $existingRequest->stage_id,
                    'status' => (string) $existingRequest->status,
                    'sourceRef' => $input->sourceRef,
                    'replayed' => true,
                    'duplicateAction' => 'reconciled',
                ];
                $this->upsertIdempotency($db, $idempotencyTable, $input->companyId, $idempotencyKey, $inputHash, $reconciled);

                return $reconciled;
            }

            // 4. Resolve pipeline & open stage
            $pipelineId = $this->resolvePipelineId($db, $pipelinesTable, $input->companyId, $input->pipelineId);
            $stageId = $this->resolveOpenStageId($db, $stagesTable, $input->companyId, $pipelineId);

            $fields = $input->sanitizedFields();
            $customFields = array_filter([
                'contact_name' => $fields['contact_name'] ?? null,
                'contact_email' => $fields['contact_email'] ?? null,
                'contact_phone' => $fields['contact_phone'] ?? null,
                'company_title' => $fields['company_title'] ?? null,
                'company_inn' => $fields['company_inn'] ?? null,
                'comment' => $fields['comment'] ?? null,
                '_source_ref' => $input->sourceRef,
                '_consent' => $input->consent,
                '_assignee_queue_ref' => $input->assigneeQueueRef,
                '_duplicate_policy' => $input->duplicatePolicy,
            ], static fn (mixed $v): bool => $v !== null && $v !== '');

            $ownerUserId = $input->actorId ?? '00000000-0000-0000-0000-000000000000';

            $db->insert(
                "INSERT INTO {$requestsTable}"
                .' (id, company_id, pipeline_id, stage_id, owner_id, subject, status, intake_channel, custom_fields)'
                .' VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?, ?, ?::jsonb)',
                [
                    $input->requestId,
                    $input->companyId,
                    $pipelineId,
                    $stageId,
                    $ownerUserId,
                    trim($input->title),
                    'new',
                    'web',
                    json_encode($customFields, JSON_THROW_ON_ERROR),
                ],
            );

            $result = [
                'requestId' => strtolower($input->requestId),
                'pipelineId' => $pipelineId,
                'stageId' => $stageId,
                'status' => 'new',
                'sourceRef' => $input->sourceRef,
                'replayed' => false,
                'duplicateAction' => $input->duplicatePolicy,
            ];

            $this->upsertIdempotency($db, $idempotencyTable, $input->companyId, $idempotencyKey, $inputHash, $result);

            return $result;
        });
    }

    /** @return array{0: string, 1: string, 2: string, 3: string} */
    private function resolveTables(ConnectionInterface $db): array
    {
        $hasV2 = (bool) $db->scalar("SELECT pg_catalog.to_regclass('sales.requests') IS NOT NULL");

        return $hasV2
            ? ['sales.requests', 'sales.idempotency_keys', 'sales.pipelines', 'sales.stages']
            : ['crm.crm_requests', 'crm.crm_idempotency_keys', 'crm.crm_pipelines', 'crm.crm_stages'];
    }

    private function resolvePipelineId(ConnectionInterface $db, string $pipelinesTable, string $companyId, ?string $requestedPipelineId): string
    {
        if ($requestedPipelineId !== null) {
            $found = $db->scalar(
                "SELECT id FROM {$pipelinesTable} WHERE company_id = ?::uuid AND id = ?::uuid AND archived_at IS NULL",
                [$companyId, $requestedPipelineId],
            );
            if (is_string($found)) {
                return $found;
            }
            throw new DomainProblem(ProblemCategory::NotFound, 'sales.pipeline_not_found', 'Sales pipeline not found.');
        }

        $default = $db->scalar(
            "SELECT id FROM {$pipelinesTable} WHERE company_id = ?::uuid AND archived_at IS NULL ORDER BY is_default DESC, created_at ASC LIMIT 1",
            [$companyId],
        );
        if (!is_string($default)) {
            throw new DomainProblem(ProblemCategory::NotFound, 'sales.pipeline_not_found', 'Default Sales pipeline not found.');
        }

        return $default;
    }

    private function resolveOpenStageId(ConnectionInterface $db, string $stagesTable, string $companyId, string $pipelineId): string
    {
        $stage = $db->scalar(
            "SELECT id FROM {$stagesTable} WHERE company_id = ?::uuid AND pipeline_id = ?::uuid AND semantics = 'open' ORDER BY sort_order ASC LIMIT 1",
            [$companyId, $pipelineId],
        );

        return is_string($stage) ? $stage : $pipelineId;
    }

    /** @param array<string, mixed> $payload */
    private function upsertIdempotency(
        ConnectionInterface $db,
        string $idempotencyTable,
        string $companyId,
        string $key,
        string $inputHash,
        array $payload,
    ): void {
        $db->statement(
            "INSERT INTO {$idempotencyTable}"
            .' (company_id, command_scope, idempotency_key, input_hash, http_status, response_payload, expires_at)'
            ." VALUES (?::uuid, ?, ?, ?, 201, ?::jsonb, pg_catalog.clock_timestamp() + interval '24 hours')"
            .' ON CONFLICT (company_id, command_scope, idempotency_key) DO UPDATE'
            .' SET http_status = 201, response_payload = EXCLUDED.response_payload, expires_at = EXCLUDED.expires_at',
            [$companyId, self::COMMAND_SCOPE, $key, $inputHash, json_encode($payload, JSON_THROW_ON_ERROR)],
        );
    }
}
