<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\SmartProcesses\Application\Services\CustomFieldIndexSynchronizer;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\CustomFieldFlsPolicyRepository;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\SmartProcessRecordRepository;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\SmartProcessTypeRepository;
use FlexCrm\Modules\SmartProcesses\Domain\Entities\CardLayout;
use FlexCrm\Modules\SmartProcesses\Domain\Entities\SmartProcessRecord;
use FlexCrm\Modules\SmartProcesses\Domain\Entities\SmartProcessType;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use JsonException;

/**
 * Updates a smart-process record with OCC version check, FLS write guard, and
 * synchronous leakproof sidecar index resynchronization in the same PG TX.
 */
#[Operation(
    id: 'smart_process.records.update',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Update a smart-process record and resynchronize sidecar indexes atomically.',
)]
#[ExposeRest(method: HttpMethod::PATCH, path: '/api/v1/smart-processes/{typeSlug}/records/{recordId}')]
#[ExposeWire(path: '/internal/v1/smart-process/records/update', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'sp_update_record',
    description: 'Update fields of an existing smart-process record with optimistic concurrency control.',
    idempotentHint: true,
)]
#[RequiresPermission('smart_process.record.edit')]
#[RequiresEntitlement(featureKey: 'smart_process.core.enabled', appSlot: 'plan:base')]
final readonly class UpdateSmartRecordAction
{
    public function __construct(
        private SmartProcessTypeRepository $types,
        private SmartProcessRecordRepository $records,
        private CustomFieldFlsPolicyRepository $flsPolicies,
        private CustomFieldIndexSynchronizer $synchronizer,
    ) {}

    #[\NoDiscard]
    public function execute(UpdateSmartRecordInput $input, OperationContext $ctx): UpdateSmartRecordOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'smart_process.active_company_required',
            detail: 'Updating a smart-process record requires an active company.',
        );

        $typeRow = $this->types->findBySlug($companyId, $input->typeSlug);
        if ($typeRow === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'smart_process.type_not_found',
                detail: sprintf('Smart process type "%s" was not found.', $input->typeSlug),
            );
        }
        $type = SmartProcessType::fromRow($typeRow);

        $existingRow = $this->records->findById($companyId, $type->id, $input->recordId);
        if ($existingRow === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'smart_process.record_not_found',
                detail: sprintf('Smart process record "%s" was not found.', $input->recordId),
            );
        }
        $existing = SmartProcessRecord::fromRow($existingRow);

        if ($existing->version !== $input->expectedVersion) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'smart_process.version_conflict',
                detail: sprintf(
                    'Record "%s" version mismatch: expected %d, actual %d.',
                    $existing->id,
                    $input->expectedVersion,
                    $existing->version,
                ),
            );
        }

        $patchFields = self::decodeJsonObject($input->customFieldsPatchJson);

        /** @var array<string, array{read_access: string, write_access: string, query_access: string, export_mcp_rag_access: string, mask_strategy: ?string}> $flsByUid */
        $flsByUid = [];
        if ($ctx->activeRoleId !== null) {
            foreach ($this->flsPolicies->listForEntityAndRole($companyId, $type->entityTypeKey, $ctx->activeRoleId->value) as $p) {
                $flsByUid[$p['field_uid']] = [
                    'read_access' => $p['read_access'],
                    'write_access' => $p['write_access'],
                    'query_access' => $p['query_access'],
                    'export_mcp_rag_access' => $p['export_mcp_rag_access'],
                    'mask_strategy' => $p['mask_strategy'],
                ];
            }
        }

        if ($ctx->activeRoleId !== null && $patchFields !== []) {
            self::assertWriteFls($flsByUid, array_keys($patchFields));
        }

        $canonicalFields = $this->synchronizer->syncForRecord(
            companyId: $companyId,
            entityTypeKey: $type->entityTypeKey,
            entityId: $existing->id,
            incomingCustomFields: $patchFields,
            partialUpdate: true,
            existingCustomFields: $existing->customFields,
        );

        $patch = ['custom_fields' => $canonicalFields];
        if ($input->title !== null) {
            $trimmedTitle = trim($input->title);
            if ($trimmedTitle === '' || mb_strlen($trimmedTitle, 'UTF-8') > 255) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'smart_process.invalid_record_title',
                    detail: 'Record title must contain between 1 and 255 characters.',
                );
            }
            $patch['title'] = $trimmedTitle;
        }
        if ($input->ownerUserId !== null) {
            $patch['owner_user_id'] = $input->ownerUserId;
        }

        $updatedRow = $this->records->update($companyId, $existing->id, $input->expectedVersion, $patch);
        if ($updatedRow === null) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'smart_process.version_conflict',
                detail: sprintf('Concurrent update conflict on record "%s".', $existing->id),
            );
        }
        $updated = SmartProcessRecord::fromRow($updatedRow);

        $projected = (new CardLayout(
            id: '',
            companyId: $companyId,
            entityType: $type->entityTypeKey,
            pipelineId: $updated->pipelineId,
            activeRoleId: $ctx->activeRoleId?->value,
        ))->projectFieldsWithFls(
            customFields: $updated->customFields,
            flsByFieldUid: $flsByUid,
            isGuest: false,
            isExportOrMcp: $ctx->channel === 'mcp',
        );

        return new UpdateSmartRecordOutput(
            recordId: $updated->id,
            entityTypeKey: $type->entityTypeKey,
            title: $updated->title,
            ownerUserId: $updated->ownerUserId,
            customFieldsJson: json_encode(
                $projected['fields'] === [] ? (object) [] : $projected['fields'],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            ),
            version: $updated->version,
            _fls_masked_fields: $projected['_fls_masked_fields'],
        );
    }

    /**
     * @param array<string, array{read_access: string, write_access: string, query_access: string, export_mcp_rag_access: string, mask_strategy: ?string}> $flsByUid
     * @param list<int|string> $fieldUids
     */
    private static function assertWriteFls(array $flsByUid, array $fieldUids): void
    {
        foreach ($fieldUids as $uid) {
            $key = (string) $uid;
            $policy = $flsByUid[$key] ?? null;
            if ($policy !== null && $policy['write_access'] !== 'editable') {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'smart_process.field_write_forbidden',
                    detail: sprintf('Active role is not permitted to write custom field "%s".', $key),
                );
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function decodeJsonObject(string $json): array
    {
        try {
            $decoded = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.invalid_json_payload',
                detail: 'customFieldsPatchJson must be valid JSON.',
                previous: $e,
            );
        }

        if (! is_array($decoded) || (array_is_list($decoded) && $decoded !== [])) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.invalid_json_payload',
                detail: 'customFieldsPatchJson must be a JSON object.',
            );
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
