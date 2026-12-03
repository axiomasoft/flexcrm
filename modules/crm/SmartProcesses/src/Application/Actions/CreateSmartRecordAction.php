<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Actions;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\SmartProcesses\Application\Services\CustomFieldIndexSynchronizer;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\CustomFieldFlsPolicyRepository;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\SmartProcessRecordRepository;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\SmartProcessTypeRepository;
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
 * Creates a record for `sp.<slug>` and synchronously projects indexed/unique/entity_ref
 * sidecar rows inside the same PostgreSQL transaction (0 runtime DDL).
 */
#[Operation(
    id: 'smart_process.records.create',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Create a smart-process record with synchronous leakproof sidecar index projection.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/smart-processes/{typeSlug}/records', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/smart-process/records/create', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'sp_create_record',
    description: 'Create a new record in a dynamic smart process sp.<slug> with validated custom fields.',
)]
#[RequiresPermission('smart_process.record.create')]
#[RequiresEntitlement(featureKey: 'smart_process.core.enabled', appSlot: 'plan:base')]
final readonly class CreateSmartRecordAction
{
    public function __construct(
        private SmartProcessTypeRepository $types,
        private SmartProcessRecordRepository $records,
        private CustomFieldFlsPolicyRepository $flsPolicies,
        private CustomFieldIndexSynchronizer $synchronizer,
    ) {}

    #[\NoDiscard]
    public function execute(CreateSmartRecordInput $input, OperationContext $ctx): CreateSmartRecordOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'smart_process.active_company_required',
            detail: 'Creating a smart-process record requires an active company.',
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

        $incomingFields = self::decodeJsonObject($input->customFieldsJson, 'customFieldsJson');

        if ($ctx->activeRoleId !== null && $incomingFields !== []) {
            $this->assertWriteFls($companyId, $type->entityTypeKey, $ctx->activeRoleId->value, array_keys($incomingFields));
        }

        $recordId = UuidV7::generate()->toString();
        $canonicalFields = $this->synchronizer->syncForRecord(
            companyId: $companyId,
            entityTypeKey: $type->entityTypeKey,
            entityId: $recordId,
            incomingCustomFields: $incomingFields,
            partialUpdate: false,
        );

        $record = new SmartProcessRecord(
            id: $recordId,
            companyId: $companyId,
            processTypeId: $type->id,
            pipelineId: $input->pipelineId,
            stageId: $input->stageId,
            ownerUserId: $input->ownerUserId ?? $ctx->actorUserId->value,
            title: trim($input->title),
            customFields: $canonicalFields,
            version: 1,
        );

        $stored = SmartProcessRecord::fromRow($this->records->insert($record->toRow()));

        return new CreateSmartRecordOutput(
            recordId: $stored->id,
            entityTypeKey: $type->entityTypeKey,
            title: $stored->title,
            pipelineId: $stored->pipelineId,
            stageId: $stored->stageId,
            ownerUserId: $stored->ownerUserId,
            customFieldsJson: json_encode(
                $stored->customFields === [] ? (object) [] : $stored->customFields,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            ),
            version: $stored->version,
            ddlStatementsExecuted: 0,
        );
    }

    /**
     * @param list<int|string> $fieldUids
     */
    private function assertWriteFls(string $companyId, string $entityTypeKey, string $roleId, array $fieldUids): void
    {
        $policies = $this->flsPolicies->listForEntityAndRole($companyId, $entityTypeKey, $roleId);
        $byField = [];
        foreach ($policies as $policy) {
            $byField[$policy['field_uid']] = $policy;
        }

        foreach ($fieldUids as $uid) {
            $key = (string) $uid;
            $policy = $byField[$key] ?? null;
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
    private static function decodeJsonObject(string $json, string $fieldName): array
    {
        try {
            $decoded = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.invalid_json_payload',
                detail: sprintf('%s must be valid JSON.', $fieldName),
                previous: $e,
            );
        }

        if (! is_array($decoded) || (array_is_list($decoded) && $decoded !== [])) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.invalid_json_payload',
                detail: sprintf('%s must be a JSON object.', $fieldName),
            );
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
