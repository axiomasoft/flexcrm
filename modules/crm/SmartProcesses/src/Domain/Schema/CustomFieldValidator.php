<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Domain\Schema;

use Brick\Math\BigDecimal;
use FlexChassis\Kernel\Money\MoneyAmount;
use FlexCrm\Modules\SmartProcesses\Contracts\CustomFieldValidator as CustomFieldValidatorApi;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\SmartProcesses\Domain\Problems\SmartProcessesProblems;
use InvalidArgumentException;

final class CustomFieldValidator implements CustomFieldValidatorApi
{
    public function validate(array $data, array $fields, string $stage, array $required = [], bool $applyDefaults = false): array
    {
        if (array_diff_key($data, $fields) !== []) {
            throw SmartProcessesProblems::fromCode('sp_unknown_custom_field');
        }
        foreach ($fields as $key => $field) {
            if ($applyDefaults && !array_key_exists($key, $data) && $field->default !== null) {
                $data[$key] = $field->default;
            }
            $value = $data[$key] ?? null;
            if (($field->required || in_array($stage, $field->requiredOn, true) || in_array($key, $required, true))
                && ($value === null || $value === [] || (is_string($value) && trim($value) === ''))) {
                throw SmartProcessesProblems::fromCode('sp_required_custom_field');
            }
            $this->validateValue($field, $value);
        }

        return $data;
    }

    public function validateValue(FieldDefinition $field, mixed $value): void
    {
        if ($value === null) {
            return;
        }
        $valid = match ($field->type) {
            FieldType::String => self::string($value, 255),
            FieldType::Text => self::string($value, 65535),
            FieldType::Integer => is_int($value),
            FieldType::Decimal => is_string($value) && preg_match('/\A-?[0-9]{1,20}(?:\.[0-9]{1,4})?\z/', $value) === 1
                && BigDecimal::of($value)->getScale() <= 4,
            FieldType::Money => is_array($value) && count($value) === 2 && is_int($value['amount_minor'] ?? null)
                && is_string($value['currency'] ?? null) && self::currency($value['currency']),
            FieldType::Boolean => is_bool($value),
            FieldType::Date => self::date($value),
            FieldType::Timestamp => self::timestamp($value),
            FieldType::Enum => in_array($value, $field->options, true),
            FieldType::MultiEnum => self::listOf($value, 100, static fn (mixed $item): bool => in_array($item, $field->options, true)),
            FieldType::User, FieldType::Department, FieldType::Entity, FieldType::File => self::references($value, $field->type),
        };
        if (!$valid) {
            throw SmartProcessesProblems::fromCode('sp_invalid_custom_field');
        }
    }

    public static function uuid(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $value) === 1;
    }

    private static function string(mixed $value, int $maxLength): bool
    {
        return is_string($value) && mb_check_encoding($value, 'UTF-8') && !str_contains($value, "\0") && mb_strlen($value) <= $maxLength;
    }

    private static function date(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $value, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    private static function timestamp(mixed $value): bool
    {
        return is_string($value)
            && preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T(?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9](?:\.[0-9]{1,6})?(?:Z|[+-](?:0[0-9]|1[0-4]):[0-5][0-9])\z/', $value) === 1
            && self::date(substr($value, 0, 10));
    }

    private static function currency(string $value): bool
    {
        try {
            return preg_match('/\A[A-Z]{3}\z/', $value) === 1 && MoneyAmount::zero($value)->currency === $value;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    private static function references(mixed $value, FieldType $type): bool
    {
        $valid = static fn (mixed $item): bool => $type !== FieldType::Entity ? self::uuid($item) :
            is_array($item) && count($item) === 2 && self::uuid($item['id'] ?? null)
            && is_string($item['kind'] ?? null) && preg_match('/\A[a-z][a-z0-9_]{0,62}\z/', $item['kind']) === 1;

        return is_array($value) && array_is_list($value) ? self::listOf($value, 20, $valid) : $valid($value);
    }

    private static function listOf(mixed $value, int $limit, callable $valid): bool
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > $limit) {
            return false;
        }
        foreach ($value as $item) {
            if (!$valid($item)) {
                return false;
            }
        }

        return true;
    }
}
