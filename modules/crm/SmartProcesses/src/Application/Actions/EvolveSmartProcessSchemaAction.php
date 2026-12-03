<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Actions;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\EntityDirectory\Application\Actions\RegisterRuntimeEntityTypeAction;
use FlexCrm\Modules\EntityDirectory\Application\Actions\RegisterRuntimeEntityTypeInput;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\CustomFieldFlsPolicyRepository;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\SmartProcessTypeRepository;
use FlexCrm\Modules\SmartProcesses\Domain\Entities\SmartProcessType;
use FlexCrm\Modules\SmartProcesses\Domain\Services\StageGateFlsConflictValidator;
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
 * Creates or evolves a dynamic Smart Process `sp.<slug>` with ZERO runtime DDL:
 * - Registers new `sp.<slug>` in EntityDirectory (`RegisterRuntimeEntityTypeAction`)
 * - Validates stage gate rules against FLS policies via `StageGateFlsConflictValidator`
 * - Supports `dryRun: true` validation without mutating persistence
 */
#[Operation(
    id: 'smart_process.schema.evolve',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Create or evolve a smart-process type, pipelines, stages, and FLS rules with 0 DDL.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/smart-processes/types/{typeSlug}/evolve')]
#[ExposeWire(path: '/internal/v1/smart-process/schemas/evolve', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'sp_evolve_schema',
    description: 'Register or evolve a dynamic smart process sp.<slug> (dry_run supported, zero runtime DDL, requires confirmation).',
    idempotentHint: true,
)]
#[RequiresPermission('smart_process.schema.manage')]
#[RequiresEntitlement(featureKey: 'smart_process.custom_create.enabled', appSlot: 'plan:base')]
final readonly class EvolveSmartProcessSchemaAction
{
    public function __construct(
        private SmartProcessTypeRepository $types,
        private CustomFieldFlsPolicyRepository $flsPolicies,
        private ?RegisterRuntimeEntityTypeAction $registerEntityType = null,
        private StageGateFlsConflictValidator $conflictValidator = new StageGateFlsConflictValidator(),
    ) {}

    #[\NoDiscard]
    public function execute(EvolveSmartProcessSchemaInput $input, OperationContext $ctx): EvolveSmartProcessSchemaOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'smart_process.active_company_required',
            detail: 'Evolving a smart-process schema requires an active company.',
        );

        $existingRow = $this->types->findBySlug($companyId, $input->typeSlug);
        $isNewType = $existingRow === null;
        $typeId = $existingRow !== null ? $existingRow['id'] : UuidV7::generate()->toString();
        $nextVersion = $existingRow !== null ? $existingRow['schema_version'] + 1 : 1;

        $entityTypeKey = 'sp.'.$input->typeSlug;
        $candidateType = new SmartProcessType(
            id: $typeId,
            companyId: $companyId,
            slug: $input->typeSlug,
            entityTypeKey: $entityTypeKey,
            title: trim($input->title),
            schemaVersion: $nextVersion,
        );

        $incomingStages = self::decodeJsonList($input->stagesJson, 'stagesJson');
        $incomingFls = self::decodeJsonList($input->flsPoliciesJson, 'flsPoliciesJson');

        // Merge existing + incoming stages & FLS policies to verify zero STAGE_GATE_FLS_CONFLICT
        $existingStages = $existingRow !== null ? $this->types->listStages($companyId, $typeId) : [];
        $existingFls = $this->flsPolicies->listForEntity($companyId, $entityTypeKey);

        $mergedStages = self::mergeStagesForValidation($existingStages, $incomingStages);
        $mergedFls = self::mergeFlsForValidation($existingFls, $incomingFls);

        $this->conflictValidator->assertNoConflicts($mergedStages, $mergedFls);

        if ($input->dryRun) {
            return new EvolveSmartProcessSchemaOutput(
                processTypeId: $candidateType->id,
                slug: $candidateType->slug,
                entityTypeKey: $candidateType->entityTypeKey,
                title: $candidateType->title,
                schemaVersion: $candidateType->schemaVersion,
                dryRun: true,
                registeredInEntityDirectory: ! $isNewType,
                stagesUpserted: count($incomingStages),
                flsPoliciesUpserted: count($incomingFls),
                ddlStatementsExecuted: 0,
            );
        }

        $registeredInDirectory = false;
        if ($isNewType && $this->registerEntityType !== null) {
            $plural = trim($input->titlePlural) !== '' ? trim($input->titlePlural) : $candidateType->title;
            $regResult = $this->registerEntityType->execute(
                new RegisterRuntimeEntityTypeInput(
                    slug: $candidateType->slug,
                    titleSingular: $candidateType->title,
                    titlePlural: $plural,
                ),
                $ctx,
            );
            $registeredInDirectory = $regResult->typeKey === $candidateType->entityTypeKey;
        }

        $storedType = SmartProcessType::fromRow($this->types->upsertType($candidateType->toRow()));

        $defaultPipelineId = null;
        $pipelines = $this->types->listPipelines($companyId, $storedType->id);
        if ($pipelines !== []) {
            $defaultPipelineId = $pipelines[0]['id'];
        } elseif ($input->defaultPipelineTitle !== null || $incomingStages !== []) {
            $pipelineRow = $this->types->upsertPipeline([
                'id' => UuidV7::generate()->toString(),
                'company_id' => $companyId,
                'process_type_id' => $storedType->id,
                'title' => trim((string) ($input->defaultPipelineTitle ?? 'Default')),
                'is_default' => true,
                'sort_order' => 100,
            ]);
            $defaultPipelineId = $pipelineRow['id'];
        }

        $stagesUpserted = 0;
        foreach ($incomingStages as $idx => $stageSpec) {
            $code = is_string($stageSpec['code'] ?? null) ? trim($stageSpec['code']) : '';
            $stageTitle = is_string($stageSpec['title'] ?? null) ? trim($stageSpec['title']) : $code;
            if ($code === '') {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'smart_process.invalid_stage_spec',
                    detail: sprintf('Stage entry at index %d requires a non-empty "code".', $idx),
                );
            }
            /** @var array<string, mixed> $gateRules */
            $gateRules = is_array($stageSpec['stage_gate_rules'] ?? null) ? $stageSpec['stage_gate_rules'] : [];
            $this->types->upsertStage([
                'id' => is_string($stageSpec['id'] ?? null) && $stageSpec['id'] !== '' ? $stageSpec['id'] : UuidV7::generate()->toString(),
                'company_id' => $companyId,
                'process_type_id' => $storedType->id,
                'pipeline_id' => is_string($stageSpec['pipeline_id'] ?? null) ? $stageSpec['pipeline_id'] : $defaultPipelineId,
                'code' => $code,
                'title' => $stageTitle,
                'sort_order' => is_int($stageSpec['sort_order'] ?? null) ? $stageSpec['sort_order'] : ($idx + 1) * 100,
                'is_terminal' => ($stageSpec['is_terminal'] ?? false) === true,
                'stage_gate_rules' => $gateRules,
            ]);
            ++$stagesUpserted;
        }

        $flsUpserted = 0;
        foreach ($incomingFls as $flsSpec) {
            $this->flsPolicies->upsertPolicy([
                'id' => is_string($flsSpec['id'] ?? null) && $flsSpec['id'] !== '' ? $flsSpec['id'] : UuidV7::generate()->toString(),
                'company_id' => $companyId,
                'entity_type_key' => $storedType->entityTypeKey,
                'field_uid' => (string) ($flsSpec['field_uid'] ?? ''),
                'role_id' => (string) ($flsSpec['role_id'] ?? ''),
                'read_access' => (string) ($flsSpec['read_access'] ?? 'visible'),
                'write_access' => (string) ($flsSpec['write_access'] ?? 'editable'),
                'query_access' => (string) ($flsSpec['query_access'] ?? 'allowed'),
                'export_mcp_rag_access' => (string) ($flsSpec['export_mcp_rag_access'] ?? 'visible'),
                'mask_strategy' => is_string($flsSpec['mask_strategy'] ?? null) ? $flsSpec['mask_strategy'] : null,
            ]);
            ++$flsUpserted;
        }

        return new EvolveSmartProcessSchemaOutput(
            processTypeId: $storedType->id,
            slug: $storedType->slug,
            entityTypeKey: $storedType->entityTypeKey,
            title: $storedType->title,
            schemaVersion: $storedType->schemaVersion,
            dryRun: false,
            registeredInEntityDirectory: $registeredInDirectory,
            stagesUpserted: $stagesUpserted,
            flsPoliciesUpserted: $flsUpserted,
            ddlStatementsExecuted: 0,
        );
    }

    /**
     * @param list<array{id: string, company_id: string, process_type_id: string, pipeline_id: ?string, code: string, title: string, sort_order: int, is_terminal: bool, stage_gate_rules: array<string, mixed>}> $existing
     * @param list<array<string, mixed>> $incoming
     * @return list<array{stage_id?: string, code?: string, stage_gate_rules: array<string, mixed>}>
     */
    private static function mergeStagesForValidation(array $existing, array $incoming): array
    {
        $byCode = [];
        foreach ($existing as $stage) {
            $byCode[$stage['code']] = [
                'stage_id' => $stage['id'],
                'code' => $stage['code'],
                'stage_gate_rules' => $stage['stage_gate_rules'],
            ];
        }
        foreach ($incoming as $stage) {
            $code = is_string($stage['code'] ?? null) ? trim($stage['code']) : '';
            if ($code === '') {
                continue;
            }
            /** @var array<string, mixed> $rules */
            $rules = is_array($stage['stage_gate_rules'] ?? null) ? $stage['stage_gate_rules'] : [];
            $byCode[$code] = [
                'code' => $code,
                'stage_gate_rules' => $rules,
            ];
        }

        return array_values($byCode);
    }

    /**
     * @param list<array{id: string, company_id: string, entity_type_key: string, field_uid: string, role_id: string, read_access: string, write_access: string, query_access: string, export_mcp_rag_access: string, mask_strategy: ?string}> $existing
     * @param list<array<string, mixed>> $incoming
     * @return list<array{field_uid: string, role_id: string, read_access: string, write_access: string}>
     */
    private static function mergeFlsForValidation(array $existing, array $incoming): array
    {
        $byKey = [];
        foreach ($existing as $row) {
            $k = $row['role_id'].'|'.$row['field_uid'];
            $byKey[$k] = [
                'field_uid' => $row['field_uid'],
                'role_id' => $row['role_id'],
                'read_access' => $row['read_access'],
                'write_access' => $row['write_access'],
            ];
        }
        foreach ($incoming as $row) {
            $roleId = is_string($row['role_id'] ?? null) ? $row['role_id'] : '';
            $fieldUid = is_string($row['field_uid'] ?? null) ? $row['field_uid'] : '';
            if ($roleId === '' || $fieldUid === '') {
                continue;
            }
            $k = $roleId.'|'.$fieldUid;
            $byKey[$k] = [
                'field_uid' => $fieldUid,
                'role_id' => $roleId,
                'read_access' => is_string($row['read_access'] ?? null) ? $row['read_access'] : 'visible',
                'write_access' => is_string($row['write_access'] ?? null) ? $row['write_access'] : 'editable',
            ];
        }

        return array_values($byKey);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function decodeJsonList(string $json, string $fieldName): array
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

        if (! is_array($decoded) || ! array_is_list($decoded)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.invalid_json_payload',
                detail: sprintf('%s must be a JSON array.', $fieldName),
            );
        }

        $result = [];
        foreach ($decoded as $item) {
            if (! is_array($item)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'smart_process.invalid_json_payload',
                    detail: sprintf('Every element of %s must be a JSON object.', $fieldName),
                );
            }
            /** @var array<string, mixed> $item */
            $result[] = $item;
        }

        return $result;
    }
}
