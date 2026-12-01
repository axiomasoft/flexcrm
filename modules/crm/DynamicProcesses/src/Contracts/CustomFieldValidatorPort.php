<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Contracts;

use FlexCrm\Modules\DynamicProcesses\Domain\Schema\FieldDefinition;

interface CustomFieldValidatorPort
{
    /** @param array<string, FieldDefinition> $fields */
    public function validate(array $data, array $fields, string $stage, array $required = [], bool $applyDefaults = false): array;

    public function validateValue(FieldDefinition $field, mixed $value): void;
}
