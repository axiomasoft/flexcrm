<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\CustomFieldDefinitionRepository;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\CustomFieldFlsPolicyRepository;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\CustomFieldIndexRepository;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\SmartProcessRecordRepository;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\SmartProcessTypeRepository;
use FlexCrm\Modules\SmartProcesses\Domain\Entities\CardLayout;
use FlexCrm\Modules\SmartProcesses\Domain\Entities\CustomFieldDefinition;
use FlexCrm\Modules\SmartProcesses\Domain\Entities\SmartProcessType;
use FlexCrm\Modules\SmartProcesses\Domain\Services\CustomFieldValueNormalizer;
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
 * Leakproof sidecar search over `smart_process.custom_field_index_entries`:
 * - Enforces FLS Anti-Oracle BEFORE executing SQL (403 on any filter or sort referencing a Hidden/query-denied field)
 * - Never executes `(custom_fields->>'f_...')::type` in WHERE or ORDER BY (enables PG 19 B-tree/GiST index pushdown under FORCE RLS)
 * - Projects returned records with FLS masking (`_fls_masked_fields`)
 */
#[Operation(
    id: 'smart_process.records.search',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Search smart-process records through leakproof sidecar typed indexes with FLS anti-oracle protection.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/smart-processes/{typeSlug}/records')]
#[ExposeWire(path: '/internal/v1/smart-process/records/search', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'sp_search_records',
    description: 'Search and sort smart-process records via leakproof sidecar indexes (enforces FLS anti-oracle).',
    readOnlyHint: true,
)]
#[RequiresPermission('smart_process.record.view')]
#[RequiresEntitlement(featureKey: 'smart_process.core.enabled', appSlot: 'plan:base')]
final readonly class SearchSmartRecordsQuery
{
    /** @var list<string> */
    private const array ALLOWED_OPERATORS = ['eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'overlaps'];

    public function __construct(
        private SmartProcessTypeRepository $types,
        private SmartProcessRecordRepository $records,
        private CustomFieldDefinitionRepository $definitions,
        private CustomFieldIndexRepository $index,
        private CustomFieldFlsPolicyRepository $flsPolicies,
        private CustomFieldValueNormalizer $normalizer = new CustomFieldValueNormalizer(),
    ) {}

    #[\NoDiscard]
    public function execute(SearchSmartRecordsInput $input, OperationContext $ctx): SearchSmartRecordsOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'smart_process.active_company_required',
            detail: 'Searching smart-process records requires an active company.',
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

        $rawFilters = self::decodeFilters($input->filtersJson);
        $limit = max(1, min(50, $input->limit));
        $offset = max(0, $input->offset);
        $isMcp = $ctx->channel === 'mcp';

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

        // Anti-oracle FLS guard BEFORE touching sidecar SQL
        foreach ($rawFilters as $filter) {
            $this->assertQueryFlsAllowed($filter['field_uid'], $flsByUid, $isMcp);
        }
        if ($input->sortFieldUid !== null && trim($input->sortFieldUid) !== '') {
            $this->assertQueryFlsAllowed(trim($input->sortFieldUid), $flsByUid, $isMcp);
        }

        /** @var array<string, CustomFieldDefinition> $defsByUid */
        $defsByUid = [];
        foreach ($this->definitions->listByEntityType($companyId, $type->entityTypeKey) as $defRow) {
            $def = CustomFieldDefinition::fromRow($defRow);
            $defsByUid[$def->fieldUid] = $def;
        }

        $sidecarFilters = [];
        foreach ($rawFilters as $filter) {
            $uid = $filter['field_uid'];
            $op = strtolower(trim($filter['op']));
            if (! in_array($op, self::ALLOWED_OPERATORS, true)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'smart_process.invalid_filter_operator',
                    detail: sprintf('Unsupported filter operator "%s".', $op),
                );
            }

            $def = $defsByUid[$uid] ?? throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.unknown_custom_field',
                detail: sprintf('Custom field "%s" is not defined on "%s".', $uid, $type->entityTypeKey),
            );

            $normalized = $this->normalizer->normalizeFilterValue($def, $filter['value']);
            $sidecarFilters[] = [
                'field_uid' => $uid,
                'column' => $normalized['column'],
                'operator' => $op,
                'value' => $normalized['value'],
                'currency_code' => $normalized['currency_code'],
            ];
        }

        $sidecarSort = null;
        if ($input->sortFieldUid !== null && trim($input->sortFieldUid) !== '') {
            $sortUid = trim($input->sortFieldUid);
            $sortDef = $defsByUid[$sortUid] ?? throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.unknown_custom_field',
                detail: sprintf('Sort field "%s" is not defined on "%s".', $sortUid, $type->entityTypeKey),
            );
            $sortColumn = CustomFieldDefinition::indexColumnForType($sortDef->fieldType);
            if ($sortColumn === null || ! $sortDef->isIndexed) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'smart_process.field_not_indexed',
                    detail: sprintf('Sort field "%s" is not indexed in custom_field_index_entries.', $sortUid),
                );
            }
            $dir = strtolower(trim($input->sortDirection));
            if (! in_array($dir, ['asc', 'desc'], true)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'smart_process.invalid_sort_direction',
                    detail: 'sortDirection must be "asc" or "desc".',
                );
            }
            $sidecarSort = [
                'field_uid' => $sortUid,
                'column' => $sortColumn,
                'direction' => $dir,
            ];
        }

        if ($sidecarFilters === [] && $sidecarSort === null) {
            $listResult = $this->records->listByProcessType(
                companyId: $companyId,
                processTypeId: $type->id,
                limit: $limit,
                offset: $offset,
            );
            $orderedRows = $listResult['rows'];
            $total = $listResult['total'];
        } else {
            $searchResult = $this->index->searchEntityIds(
                companyId: $companyId,
                entityTypeKey: $type->entityTypeKey,
                filters: $sidecarFilters,
                sort: $sidecarSort,
                limit: $limit,
                offset: $offset,
            );
            $total = $searchResult['total'];

            $recordsById = [];
            if ($searchResult['ids'] !== []) {
                foreach ($this->records->findByIds($companyId, $type->id, $searchResult['ids']) as $row) {
                    $recordsById[$row['id']] = $row;
                }
            }

            $orderedRows = [];
            foreach ($searchResult['ids'] as $id) {
                if (isset($recordsById[$id])) {
                    $orderedRows[] = $recordsById[$id];
                }
            }
        }

        $defaultLayout = new CardLayout(
            id: '',
            companyId: $companyId,
            entityType: $type->entityTypeKey,
            pipelineId: null,
            activeRoleId: null,
        );

        $items = [];
        /** @var array<string, true> $allMasked */
        $allMasked = [];
        foreach ($orderedRows as $row) {
            $projected = $defaultLayout->projectFieldsWithFls(
                customFields: $row['custom_fields'],
                flsByFieldUid: $flsByUid,
                isGuest: false,
                isExportOrMcp: $isMcp,
            );
            foreach ($projected['_fls_masked_fields'] as $m) {
                $allMasked[$m] = true;
            }
            $items[] = [
                'record_id' => $row['id'],
                'title' => $row['title'],
                'pipeline_id' => $row['pipeline_id'],
                'stage_id' => $row['stage_id'],
                'owner_user_id' => $row['owner_user_id'],
                'version' => $row['version'],
                'custom_fields_json' => json_encode(
                    $projected['fields'] === [] ? (object) [] : $projected['fields'],
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
                ),
            ];
        }

        $maskedList = array_keys($allMasked);
        sort($maskedList, SORT_STRING);

        return new SearchSmartRecordsOutput(
            entityTypeKey: $type->entityTypeKey,
            items: $items,
            total: $total,
            limit: $limit,
            offset: $offset,
            _fls_masked_fields: $maskedList,
        );
    }

    /**
     * @param array<string, array{read_access: string, write_access: string, query_access: string, export_mcp_rag_access: string, mask_strategy: ?string}> $flsByUid
     */
    private function assertQueryFlsAllowed(string $fieldUid, array $flsByUid, bool $isMcp): void
    {
        $policy = $flsByUid[$fieldUid] ?? null;
        if ($policy === null) {
            return;
        }

        $hiddenRead = $policy['read_access'] === 'hidden';
        $deniedQuery = $policy['query_access'] === 'denied';
        $hiddenMcp = $isMcp && $policy['export_mcp_rag_access'] === 'hidden';

        if ($hiddenRead || $deniedQuery || $hiddenMcp) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'smart_process.fls_query_forbidden',
                detail: sprintf('Filtering or sorting by FLS-restricted field "%s" is forbidden.', $fieldUid),
            );
        }
    }

    /**
     * @return list<array{field_uid: string, op: string, value: mixed}>
     */
    private static function decodeFilters(string $json): array
    {
        try {
            $decoded = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.invalid_json_payload',
                detail: 'filtersJson must be valid JSON.',
                previous: $e,
            );
        }

        if (! is_array($decoded) || ! array_is_list($decoded)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.invalid_json_payload',
                detail: 'filtersJson must be a JSON array.',
            );
        }

        $filters = [];
        foreach ($decoded as $idx => $item) {
            if (! is_array($item) || ! is_string($item['field_uid'] ?? null) || ! is_string($item['op'] ?? null)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'smart_process.invalid_filter_spec',
                    detail: sprintf('Filter at index %d requires string field_uid and op.', $idx),
                );
            }
            $filters[] = [
                'field_uid' => trim($item['field_uid']),
                'op' => trim($item['op']),
                'value' => $item['value'] ?? null,
            ];
        }

        return $filters;
    }
}
