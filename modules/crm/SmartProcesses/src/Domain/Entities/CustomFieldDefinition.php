<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Domain\Entities;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Custom field definition across all 17 canonical ConstructorSDK field types.
 *
 * Enforces zero runtime DDL invariants, inline options cap (<= 200; > 200 requires `dictionary_ref`),
 * decimal scale bounds (0..6), and sidecar index/uniqueness eligibility.
 */
final readonly class CustomFieldDefinition
{
    public const int MAX_INDEXED_FIELDS = 15;

    public const int MAX_UNIQUE_FIELDS = 5;

    public const int MAX_INLINE_OPTIONS = 200;

    public const string FIELD_UID_PATTERN = '/\Af_[0-9a-z]{8,32}\z/';

    public const string FIELD_SLUG_PATTERN = '/\A[a-z][a-z0-9_]{0,62}\z/';

    public const string ENTITY_TYPE_PATTERN = '/\A[a-z][a-z0-9_]{1,31}\.[a-z][a-z0-9_]{1,47}\z/';

    /** @var list<string> */
    public const array TYPES = [
        'text',
        'long_text',
        'integer',
        'decimal_scaled',
        'money',
        'boolean',
        'date',
        'datetime',
        'date_range',
        'enum_single',
        'enum_multi',
        'dictionary_ref',
        'user_ref',
        'department_ref',
        'entity_ref',
        'vaulter_file',
        'formula',
    ];

    /** @var list<string> */
    public const array NON_INDEXABLE_TYPES = [
        'long_text',
        'formula',
    ];

    /** @var list<string> */
    public const array NON_UNIQUE_TYPES = [
        'long_text',
        'boolean',
        'enum_multi',
        'formula',
    ];

    /**
     * @param array<string, mixed>|null $formulaAst
     * @param array<string, mixed> $configJson
     * @param list<array{id?: string, company_id?: string, field_definition_id?: string, option_key: string, label: string, sort_order?: int}> $options
     */
    public function __construct(
        public string $id,
        public string $companyId,
        public string $entityTypeKey,
        public string $fieldUid,
        public string $fieldSlug,
        public string $fieldType,
        public ?int $decimalScale = null,
        public ?string $dictionaryId = null,
        public ?array $formulaAst = null,
        public bool $isIndexed = false,
        public bool $isUnique = false,
        public bool $isRequired = false,
        public array $configJson = [],
        public array $options = [],
    ) {
        if (preg_match(self::ENTITY_TYPE_PATTERN, $entityTypeKey) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.invalid_entity_type_key',
                detail: sprintf('Entity type key "%s" is malformed.', $entityTypeKey),
            );
        }

        if (preg_match(self::FIELD_UID_PATTERN, $fieldUid) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.invalid_field_uid',
                detail: sprintf('Field UID "%s" must match ^f_[0-9a-z]{8,32}$.', $fieldUid),
            );
        }

        if (preg_match(self::FIELD_SLUG_PATTERN, $fieldSlug) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.invalid_field_slug',
                detail: sprintf('Field slug "%s" must match ^[a-z][a-z0-9_]{0,62}$.', $fieldSlug),
            );
        }

        if (! in_array($fieldType, self::TYPES, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.unsupported_field_type',
                detail: sprintf('Unsupported custom field type "%s".', $fieldType),
            );
        }

        if ($fieldType === 'decimal_scaled') {
            if ($decimalScale === null || $decimalScale < 0 || $decimalScale > 6) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'smart_process.invalid_decimal_scale',
                    detail: 'decimal_scaled fields require decimal_scale within 0..6.',
                );
            }
        } elseif ($decimalScale !== null) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.unexpected_decimal_scale',
                detail: 'decimal_scale is only valid for decimal_scaled fields.',
            );
        }

        if ($fieldType === 'dictionary_ref' && ($dictionaryId === null || trim($dictionaryId) === '')) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.dictionary_ref_required',
                detail: 'dictionary_ref fields require a non-empty dictionary_id.',
            );
        }

        if ($fieldType === 'formula' && $formulaAst === null) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.formula_ast_required',
                detail: 'formula fields require a non-null formula_ast.',
            );
        }

        if ($fieldType !== 'formula' && $formulaAst !== null) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.unexpected_formula_ast',
                detail: 'formula_ast is only valid for formula fields.',
            );
        }

        if (count($options) > self::MAX_INLINE_OPTIONS) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.options_require_dictionary_ref',
                detail: sprintf(
                    'Inline options count (%d) exceeds %d; use dictionary_ref instead.',
                    count($options),
                    self::MAX_INLINE_OPTIONS,
                ),
            );
        }

        if ($isIndexed && in_array($fieldType, self::NON_INDEXABLE_TYPES, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.field_not_indexable',
                detail: sprintf('Field type "%s" cannot be indexed in custom_field_index_entries.', $fieldType),
            );
        }

        if ($isUnique && (! $isIndexed || in_array($fieldType, self::NON_UNIQUE_TYPES, true))) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.field_not_unique_eligible',
                detail: sprintf('Field type "%s" cannot be marked unique (and unique fields must be indexed).', $fieldType),
            );
        }
    }

    /**
     * Maps a canonical field type to its typed leakproof column in `smart_process.custom_field_index_entries`.
     */
    #[\NoDiscard]
    public static function indexColumnForType(string $fieldType): ?string
    {
        return match ($fieldType) {
            'text', 'enum_single', 'enum_multi' => 'val_text',
            'integer', 'money' => 'val_num',
            'decimal_scaled' => 'val_decimal',
            'boolean' => 'val_bool',
            'date', 'datetime' => 'val_ts',
            'date_range' => 'val_range',
            'dictionary_ref', 'user_ref', 'department_ref', 'entity_ref', 'vaulter_file' => 'val_uuid',
            default => null,
        };
    }

    /**
     * @param array{id: string, company_id: string, entity_type_key: string, field_uid: string, field_slug: string, field_type: string, decimal_scale: ?int, dictionary_id: ?string, formula_ast: ?array<string, mixed>, is_indexed: bool, is_unique: bool, is_required: bool, config_json: array<string, mixed>, options: list<array{id: string, company_id: string, field_definition_id: string, option_key: string, label: string, sort_order: int}>} $row
     */
    #[\NoDiscard]
    public static function fromRow(array $row): self
    {
        return new self(
            id: $row['id'],
            companyId: $row['company_id'],
            entityTypeKey: $row['entity_type_key'],
            fieldUid: $row['field_uid'],
            fieldSlug: $row['field_slug'],
            fieldType: $row['field_type'],
            decimalScale: $row['decimal_scale'],
            dictionaryId: $row['dictionary_id'],
            formulaAst: $row['formula_ast'],
            isIndexed: $row['is_indexed'],
            isUnique: $row['is_unique'],
            isRequired: $row['is_required'],
            configJson: $row['config_json'],
            options: $row['options'],
        );
    }

    /**
     * @return array{id: string, company_id: string, entity_type_key: string, field_uid: string, field_slug: string, field_type: string, decimal_scale: ?int, dictionary_id: ?string, formula_ast: ?array<string, mixed>, is_indexed: bool, is_unique: bool, is_required: bool, config_json: array<string, mixed>, options: list<array{id: string, company_id: string, field_definition_id: string, option_key: string, label: string, sort_order: int}>}
     */
    #[\NoDiscard]
    public function toRow(): array
    {
        $normalizedOptions = [];
        foreach ($this->options as $idx => $opt) {
            $normalizedOptions[] = [
                'id' => $opt['id'] ?? '',
                'company_id' => $opt['company_id'] ?? $this->companyId,
                'field_definition_id' => $opt['field_definition_id'] ?? $this->id,
                'option_key' => $opt['option_key'],
                'label' => $opt['label'],
                'sort_order' => $opt['sort_order'] ?? $idx,
            ];
        }

        return [
            'id' => $this->id,
            'company_id' => $this->companyId,
            'entity_type_key' => $this->entityTypeKey,
            'field_uid' => $this->fieldUid,
            'field_slug' => $this->fieldSlug,
            'field_type' => $this->fieldType,
            'decimal_scale' => $this->decimalScale,
            'dictionary_id' => $this->dictionaryId,
            'formula_ast' => $this->formulaAst,
            'is_indexed' => $this->isIndexed,
            'is_unique' => $this->isUnique,
            'is_required' => $this->isRequired,
            'config_json' => $this->configJson,
            'options' => $normalizedOptions,
        ];
    }
}
