<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Application\Schema\Services;

use FlexCrm\Modules\DynamicProcesses\Contracts\CustomFieldValidatorPort;
use FlexCrm\Modules\DynamicProcesses\Domain\Schema\FieldDefinition;
use FlexCrm\Modules\DynamicProcesses\Domain\Schema\FieldType;
use FlexCrm\Modules\DynamicProcesses\Domain\SmartProcess\SmartProcessProblem;
use stdClass;

final readonly class FieldSchema
{
    public function __construct(private CustomFieldValidatorPort $validator) {}

    public function parse(array $input): array
    {
        $fields = [];
        foreach ($input as $values) {
            $field = FieldDefinition::fromInput($values);
            if (isset($fields[$field->key])) {
                throw new SmartProcessProblem('sp_duplicate_field');
            }
            $this->validator->validateValue($field, $field->default);
            $fields[$field->key] = $field;
        }

        return $fields;
    }

    public function definitions(array $rows): array
    {
        return array_map($this->definition(...), $rows);
    }

    public function definition(stdClass $row): FieldDefinition
    {
        return new FieldDefinition(
            $row->field_key, FieldType::from($row->field_type), $row->is_required,
            json_decode($row->statuses_json, true, flags: JSON_THROW_ON_ERROR),
            json_decode($row->options_json, true, flags: JSON_THROW_ON_ERROR),
            json_decode($row->default_value_json ?? 'null', true, flags: JSON_THROW_ON_ERROR),
            $row->is_indexed, $row->is_unique, $row->is_trgm_indexed,
        );
    }
}
