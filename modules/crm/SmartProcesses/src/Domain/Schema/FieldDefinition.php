<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Domain\Schema;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\SmartProcesses\Domain\Problems\SmartProcessesProblems;

final readonly class FieldDefinition
{
    public function __construct(
        public string $key,
        public FieldType $type,
        public bool $required,
        public array $requiredOn,
        public array $options,
        public mixed $default,
        public bool $indexed,
        public bool $unique,
        public bool $trigram,
    ) {
        if (preg_match('/\A[a-z][a-z0-9_]{1,62}\z/', $key) !== 1
            || ($indexed && $type->projection() === null)
            || ($unique && (!$indexed || !$type->allowsUnique()))
            || ($trigram && (!$indexed || $type !== FieldType::String))) {
            throw SmartProcessesProblems::fromCode('sp_invalid_field_definition');
        }

        if (in_array($type, [FieldType::Enum, FieldType::MultiEnum], true)) {
            if ($options === [] || !array_is_list($options) || count($options) > 100) {
                throw SmartProcessesProblems::fromCode('sp_invalid_field_options');
            }
            foreach ($options as $option) {
                if (!is_string($option) || trim($option) === '' || !mb_check_encoding($option, 'UTF-8') || str_contains($option, "\0") || mb_strlen($option) > 255) {
                    throw SmartProcessesProblems::fromCode('sp_invalid_field_options');
                }
            }
            if (count(array_unique(array_map(static fn (string $value): string => mb_strtolower(trim($value, ' ')), $options))) !== count($options)) {
                throw SmartProcessesProblems::fromCode('sp_invalid_field_options');
            }
        } elseif ($options !== []) {
            throw SmartProcessesProblems::fromCode('sp_invalid_field_options');
        }
    }

    public static function fromInput(array $field): self
    {
        return new self(
            $field['key'], FieldType::from($field['type']), $field['required'] ?? false,
            $field['required_on_statuses'] ?? [], $field['options'] ?? [], $field['default'] ?? null,
            $field['is_indexed'] ?? false, $field['is_unique'] ?? false, $field['is_trgm_indexed'] ?? false,
        );
    }

    public function withIndex(bool $indexed, bool $unique, bool $trigram): self
    {
        return new self($this->key, $this->type, $this->required, $this->requiredOn, $this->options, $this->default,
            $indexed, $unique, $trigram);
    }
}
