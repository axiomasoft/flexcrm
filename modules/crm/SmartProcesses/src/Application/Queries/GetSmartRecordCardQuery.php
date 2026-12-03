<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\CardLayoutRepository;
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

/**
 * Loads a smart-process record card with deterministic `CardLayout` selection
 * and recursive 4-contour FLS projection (`Hidden` stripped, `Masked` masked + `_fls_masked_fields`).
 */
#[Operation(
    id: 'smart_process.records.get_card',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Get a smart-process record card projected with CardLayout and 4-contour FLS.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/smart-processes/{typeSlug}/records/{recordId}')]
#[ExposeWire(path: '/internal/v1/smart-process/records/get-card', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'sp_get_record_card',
    description: 'Fetch a smart-process record card with CardLayout tabs and FLS masking (_fls_masked_fields).',
    readOnlyHint: true,
)]
#[RequiresPermission('smart_process.record.view')]
#[RequiresEntitlement(featureKey: 'smart_process.core.enabled', appSlot: 'plan:base')]
final readonly class GetSmartRecordCardQuery
{
    public function __construct(
        private SmartProcessTypeRepository $types,
        private SmartProcessRecordRepository $records,
        private CardLayoutRepository $layouts,
        private CustomFieldFlsPolicyRepository $flsPolicies,
    ) {}

    #[\NoDiscard]
    public function execute(GetSmartRecordCardInput $input, OperationContext $ctx): GetSmartRecordCardOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'smart_process.active_company_required',
            detail: 'Reading a smart-process record card requires an active company.',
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

        $recordRow = $this->records->findById($companyId, $type->id, $input->recordId);
        if ($recordRow === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'smart_process.record_not_found',
                detail: sprintf('Smart process record "%s" was not found.', $input->recordId),
            );
        }
        $record = SmartProcessRecord::fromRow($recordRow);

        $activeRoleId = $ctx->activeRoleId?->value;
        $layoutRow = $this->layouts->findBestMatch($companyId, $type->entityTypeKey, $record->pipelineId, $activeRoleId);
        $layout = $layoutRow !== null
            ? CardLayout::fromRow($layoutRow)
            : new CardLayout(
                id: '',
                companyId: $companyId,
                entityType: $type->entityTypeKey,
                pipelineId: $record->pipelineId,
                activeRoleId: $activeRoleId,
            );

        /** @var array<string, array{read_access: string, write_access: string, query_access: string, export_mcp_rag_access: string, mask_strategy: ?string}> $flsByUid */
        $flsByUid = [];
        if ($activeRoleId !== null) {
            foreach ($this->flsPolicies->listForEntityAndRole($companyId, $type->entityTypeKey, $activeRoleId) as $p) {
                $flsByUid[$p['field_uid']] = [
                    'read_access' => $p['read_access'],
                    'write_access' => $p['write_access'],
                    'query_access' => $p['query_access'],
                    'export_mcp_rag_access' => $p['export_mcp_rag_access'],
                    'mask_strategy' => $p['mask_strategy'],
                ];
            }
        }

        $projected = $layout->projectFieldsWithFls(
            customFields: $record->customFields,
            flsByFieldUid: $flsByUid,
            isGuest: $input->guestMode,
            isExportOrMcp: $ctx->channel === 'mcp',
        );

        return new GetSmartRecordCardOutput(
            recordId: $record->id,
            entityTypeKey: $type->entityTypeKey,
            title: $record->title,
            pipelineId: $record->pipelineId,
            stageId: $record->stageId,
            ownerUserId: $record->ownerUserId,
            version: $record->version,
            layoutId: $layoutRow !== null ? $layout->id : null,
            tabsSchemaJson: json_encode(
                $projected['tabs'],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            ),
            fieldsJson: json_encode(
                $projected['fields'] === [] ? (object) [] : $projected['fields'],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            ),
            kanbanPreviewFields: $projected['kanban_preview_fields'],
            quickCreateFields: $projected['quick_create_fields'],
            guestSafeFields: $projected['guest_safe_fields'],
            _fls_masked_fields: $projected['_fls_masked_fields'],
        );
    }
}
