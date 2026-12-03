<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Contracts;

use FlexCrm\Modules\SmartProcesses\Domain\Schema\FieldDefinition;

interface CustomFieldValidatorPort
{
    /** @param array<string, FieldDefinition> $fields */
    public function validate(array $data, array $fields, string $stage, array $required = [], bool $applyDefaults = false): array;

    public function validateValue(FieldDefinition $field, mixed $value): void;
}
