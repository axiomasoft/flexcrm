<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Schema\Services;

use FlexCrm\Modules\SmartProcesses\Contracts\CustomFieldValidator;
use FlexCrm\Modules\SmartProcesses\Domain\Schema\FieldDefinition;
use FlexCrm\Modules\SmartProcesses\Domain\Schema\FieldType;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\SmartProcesses\Domain\Problems\SmartProcessesProblems;
use stdClass;

final readonly class FieldSchema
{
    public function __construct(private CustomFieldValidator $validator) {}

    public function parse(array $input): array
    {
        $fields = [];
        foreach ($input as $values) {
            $field = FieldDefinition::fromInput($values);
            if (isset($fields[$field->key])) {
                throw SmartProcessesProblems::fromCode('sp_duplicate_field');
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
