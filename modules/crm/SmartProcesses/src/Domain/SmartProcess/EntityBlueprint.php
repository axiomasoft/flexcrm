<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Domain\SmartProcess;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\SmartProcesses\Domain\Problems\SmartProcessesProblems;
use FlexCrm\Modules\SmartProcesses\Domain\Schema\CustomFieldValidator;
use FlexCrm\Modules\SmartProcesses\Domain\Schema\FieldType;

final class EntityBlueprint
{
    public const array PROPERTIES = ['slug', 'name', 'plural_name', 'icon', 'allow_kanban', 'is_lockable', 'default_proc_def_id'];

    public static function slug(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[a-z][a-z0-9_]{0,62}\z/', $value) === 1;
    }

    public static function validate(array $input, bool $create): void
    {
        if (array_diff(array_keys($input), [...self::PROPERTIES, 'fields', 'stages']) !== []
            || ($create && (!self::slug($input['slug'] ?? null) || ($input['slug'] ?? null) === 'entity' || !isset($input['name'])))
            || (!$create && ($input === [] || array_key_exists('slug', $input) || array_key_exists('fields', $input)))) {
            throw SmartProcessesProblems::fromCode('sp_invalid_entity');
        }
        foreach ($input as $key => $value) {
            $valid = match ($key) {
                'slug' => self::slug($value),
                'name' => self::name($value),
                'plural_name', 'icon' => $value === null || self::name($value),
                'allow_kanban', 'is_lockable' => is_bool($value),
                'default_proc_def_id' => $value === null || CustomFieldValidator::uuid($value),
                'fields' => is_array($value) && array_is_list($value) && count($value) <= 100,
                'stages' => is_array($value) && array_is_list($value) && $value !== [] && count($value) <= 100,
                default => false,
            };
            if (!$valid) {
                throw SmartProcessesProblems::fromCode('sp_invalid_entity');
            }
        }
        foreach ($input['fields'] ?? [] as $field) {
            self::field($field);
        }
    }

    public static function stages(array $stages, array $fieldKeys): void
    {
        $slugs = [];
        $initial = 0;
        foreach ($stages as $stage) {
            if (!is_array($stage)
                || array_diff(array_keys($stage), ['slug', 'name', 'kind', 'required_field_keys', 'allowed_next', 'on_enter_proc_def_id']) !== []
                || !self::slug($stage['slug'] ?? null) || !self::name($stage['name'] ?? null)
                || isset($slugs[$stage['slug']]) || !in_array($stage['kind'] ?? null, ['initial', 'active', 'won', 'lost', 'cancelled'], true)
                || !self::slugs($stage['required_field_keys'] ?? []) || !self::slugs($stage['allowed_next'] ?? [])
                || array_diff($stage['required_field_keys'] ?? [], $fieldKeys) !== []
                || (isset($stage['on_enter_proc_def_id']) && !CustomFieldValidator::uuid($stage['on_enter_proc_def_id']))) {
                throw SmartProcessesProblems::fromCode('sp_invalid_stage_definition');
            }
            $slugs[$stage['slug']] = true;
            $initial += (int) ($stage['kind'] === 'initial');
        }
        if ($initial !== 1) {
            throw SmartProcessesProblems::fromCode('sp_initial_stage_required');
        }
        foreach ($stages as $stage) {
            $allowed = $stage['allowed_next'] ?? [];
            if (array_diff($allowed, array_keys($slugs)) !== [] || in_array($stage['slug'], $allowed, true)) {
                throw SmartProcessesProblems::fromCode('sp_invalid_stage_definition');
            }
        }
    }

    private static function field(mixed $field): void
    {
        if (!is_array($field)
            || array_diff(array_keys($field), ['key', 'type', 'required', 'required_on_statuses', 'options', 'default', 'is_indexed', 'is_unique', 'is_trgm_indexed']) !== []
            || !self::slug($field['key'] ?? null) || !is_string($field['type'] ?? null) || FieldType::tryFrom($field['type']) === null
            || !self::slugs($field['required_on_statuses'] ?? []) || !is_array($field['options'] ?? [])) {
            throw SmartProcessesProblems::fromCode('sp_invalid_field_definition');
        }
        foreach (['required', 'is_indexed', 'is_unique', 'is_trgm_indexed'] as $flag) {
            if (array_key_exists($flag, $field) && !is_bool($field[$flag])) {
                throw SmartProcessesProblems::fromCode('sp_invalid_field_definition');
            }
        }
    }

    private static function name(mixed $value): bool
    {
        return is_string($value) && mb_check_encoding($value, 'UTF-8') && !str_contains($value, "\0")
            && trim($value) !== '' && mb_strlen($value) <= 255;
    }

    private static function slugs(mixed $values): bool
    {
        return is_array($values) && array_is_list($values) && count($values) <= 100
            && count(array_filter($values, self::slug(...))) === count($values);
    }
}
