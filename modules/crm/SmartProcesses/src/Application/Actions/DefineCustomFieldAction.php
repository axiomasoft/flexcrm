<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Actions;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\CustomFieldDefinitionRepository;
use FlexCrm\Modules\SmartProcesses\Domain\Entities\CustomFieldDefinition;
use FlexCrm\Modules\SmartProcesses\Domain\Services\FormulaAstValidator;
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
 * Defines or updates a custom field metadata row on an entity type with ZERO runtime DDL:
 * - Enforces <= 15 indexed fields and <= 5 unique fields per entity type
 * - Rejects > 200 inline options (forces `dictionary_ref`)
 * - Validates acyclic formula AST graphs via `FormulaAstValidator`
 */
#[Operation(
    id: 'constructors.fields.define',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Define a custom field across 17 canonical types with sidecar index/unique quotas and 0 DDL.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/constructors/entities/{entityType}/fields', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/constructors/fields/define', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'constructors_define_custom_field',
    description: 'Define or update a custom field on an entity type (<=15 indexed, <=5 unique, 0 runtime DDL, requires confirmation).',
    idempotentHint: true,
)]
#[RequiresPermission('smart_process.schema.manage')]
#[RequiresEntitlement(featureKey: 'smart_process.custom_create.enabled', appSlot: 'plan:base')]
final readonly class DefineCustomFieldAction
{
    public function __construct(
        private CustomFieldDefinitionRepository $definitions,
        private FormulaAstValidator $formulaValidator = new FormulaAstValidator(),
    ) {}

    #[\NoDiscard]
    public function execute(DefineCustomFieldInput $input, OperationContext $ctx): DefineCustomFieldOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'smart_process.active_company_required',
            detail: 'Defining a custom field requires an active company.',
        );

        $formulaAst = $input->formulaAstJson !== null
            ? self::decodeJsonObject($input->formulaAstJson, 'formulaAstJson')
            : null;
        $config = self::decodeJsonObject($input->configJson, 'configJson');
        $options = self::decodeOptions($input->optionsJson);

        $existingList = $this->definitions->listByEntityType($companyId, $input->entityTypeKey);
        $existingByUid = null;
        $indexedOthers = 0;
        $uniqueOthers = 0;
        /** @var array<string, array<string, mixed>> $formulaAsts */
        $formulaAsts = [];
        /** @var array<string, string> $fieldTypesByUid */
        $fieldTypesByUid = [];

        foreach ($existingList as $row) {
            $fieldTypesByUid[$row['field_uid']] = $row['field_type'];
            if ($row['field_uid'] === $input->fieldUid) {
                $existingByUid = $row;

                continue;
            }
            if ($row['is_indexed']) {
                ++$indexedOthers;
            }
            if ($row['is_unique']) {
                ++$uniqueOthers;
            }
            if ($row['field_type'] === 'formula' && $row['formula_ast'] !== null) {
                $formulaAsts[$row['field_uid']] = $row['formula_ast'];
            }
        }

        if ($input->isIndexed && ($indexedOthers + 1) > CustomFieldDefinition::MAX_INDEXED_FIELDS) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.index_quota_exceeded',
                detail: sprintf(
                    'Quota exceeded: entity type "%s" allows at most %d indexed custom fields.',
                    $input->entityTypeKey,
                    CustomFieldDefinition::MAX_INDEXED_FIELDS,
                ),
            );
        }

        if ($input->isUnique && ($uniqueOthers + 1) > CustomFieldDefinition::MAX_UNIQUE_FIELDS) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.unique_quota_exceeded',
                detail: sprintf(
                    'Quota exceeded: entity type "%s" allows at most %d unique custom fields.',
                    $input->entityTypeKey,
                    CustomFieldDefinition::MAX_UNIQUE_FIELDS,
                ),
            );
        }

        $fieldId = $existingByUid !== null ? $existingByUid['id'] : UuidV7::generate()->toString();
        $definition = new CustomFieldDefinition(
            id: $fieldId,
            companyId: $companyId,
            entityTypeKey: $input->entityTypeKey,
            fieldUid: $input->fieldUid,
            fieldSlug: $input->fieldSlug,
            fieldType: $input->fieldType,
            decimalScale: $input->decimalScale,
            dictionaryId: $input->dictionaryId,
            formulaAst: $formulaAst,
            isIndexed: $input->isIndexed,
            isUnique: $input->isUnique,
            isRequired: $input->isRequired,
            configJson: $config,
            options: $options,
        );

        $fieldTypesByUid[$definition->fieldUid] = $definition->fieldType;
        if ($definition->fieldType === 'formula' && $definition->formulaAst !== null) {
            $formulaAsts[$definition->fieldUid] = $definition->formulaAst;
            $ignoredOrder = $this->formulaValidator->validateGraph($formulaAsts, $fieldTypesByUid);
            unset($ignoredOrder);
        }

        $storedRow = $this->definitions->upsertDefinition($definition->toRow(), $options);
        $stored = CustomFieldDefinition::fromRow($storedRow);

        return new DefineCustomFieldOutput(
            fieldDefinitionId: $stored->id,
            entityTypeKey: $stored->entityTypeKey,
            fieldUid: $stored->fieldUid,
            fieldSlug: $stored->fieldSlug,
            fieldType: $stored->fieldType,
            isIndexed: $stored->isIndexed,
            isUnique: $stored->isUnique,
            isRequired: $stored->isRequired,
            optionsCount: count($stored->options),
            ddlStatementsExecuted: 0,
        );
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

    /**
     * @return list<array{option_key: string, label: string, sort_order: int}>
     */
    private static function decodeOptions(string $json): array
    {
        try {
            $decoded = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.invalid_json_payload',
                detail: 'optionsJson must be valid JSON.',
                previous: $e,
            );
        }

        if (! is_array($decoded) || ! array_is_list($decoded)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.invalid_json_payload',
                detail: 'optionsJson must be a JSON array.',
            );
        }

        $result = [];
        foreach ($decoded as $idx => $item) {
            if (! is_array($item) || ! is_string($item['option_key'] ?? null) || ! is_string($item['label'] ?? null)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'smart_process.invalid_enum_option',
                    detail: sprintf('Option at index %d requires string option_key and label.', $idx),
                );
            }
            $result[] = [
                'option_key' => trim($item['option_key']),
                'label' => trim($item['label']),
                'sort_order' => is_int($item['sort_order'] ?? null) ? $item['sort_order'] : $idx,
            ];
        }

        return $result;
    }
}
