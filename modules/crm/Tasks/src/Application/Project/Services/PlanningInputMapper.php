<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Project\Services;

use DateTimeImmutable;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;

/**
 * Shared DTO field validation and snake_case mapping for Tasks planning operations.
 */
final class PlanningInputMapper
{
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';
    private const array AUTO_STATUSES = ['open', 'in_progress', 'waiting', 'review', 'done', 'cancelled'];
    private const array SPRINT_STATUSES = ['planned', 'active', 'closed'];

    public static function uuidOrNull(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (preg_match(self::UUID_PATTERN, $value) !== 1) {
            throw self::invalid();
        }

        return strtolower($value);
    }

    public static function requireUuid(string $value): string
    {
        return self::uuidOrNull($value) ?? throw self::invalid();
    }

    /**
     * @param array<string, mixed> $optional
     * @param list<string> $providedFields
     * @param array<string, mixed> $required
     * @return array<string, mixed>
     */
    public static function collectProvided(array $required, array $optional, array $providedFields, bool $requireAny = false): array
    {
        $fields = $required;
        foreach ($optional as $key => $val) {
            if ($providedFields !== [] ? in_array($key, $providedFields, true) : $val !== null) {
                $fields[$key] = $val;
            }
        }
        if ($requireAny && $fields === []) {
            throw self::invalid();
        }

        return $fields;
    }

    /**
     * @param list<string>|null $keys
     * @return list<string>|null
     */
    public static function validateRequiredFieldKeys(?array $keys): ?array
    {
        if ($keys === null) {
            return null;
        }
        if (count($keys) > 100 || !array_is_list($keys)) {
            throw self::invalid();
        }
        foreach ($keys as $key) {
            if (!is_string($key) || preg_match('/\A[a-z][a-z0-9_]{0,62}\z/', $key) !== 1) {
                throw self::invalid();
            }
        }

        return $keys;
    }

    public static function validateStageFields(array $fields): void
    {
        if (isset($fields['name']) && (!is_string($fields['name']) || $fields['name'] === '' || mb_strlen($fields['name']) > 255)) {
            throw self::invalid();
        }
        if (isset($fields['auto_status']) && !in_array($fields['auto_status'], self::AUTO_STATUSES, true)) {
            throw self::invalid();
        }
        if (isset($fields['sort_order']) && ($fields['sort_order'] < 0 || $fields['sort_order'] > 2147483647)) {
            throw self::invalid();
        }
        if (isset($fields['wip_limit']) && ($fields['wip_limit'] < 1 || $fields['wip_limit'] > 2147483647)) {
            throw self::invalid();
        }
        if (isset($fields['required_field_keys'])) {
            self::validateRequiredFieldKeys($fields['required_field_keys']);
        }
    }

    public static function validateSprintFields(array $fields): void
    {
        if (isset($fields['name']) && (!is_string($fields['name']) || $fields['name'] === '' || mb_strlen($fields['name']) > 255)) {
            throw self::invalid();
        }
        if (isset($fields['goal']) && mb_strlen((string) $fields['goal']) > 4000) {
            throw self::invalid();
        }
        if (isset($fields['status']) && !in_array($fields['status'], self::SPRINT_STATUSES, true)) {
            throw self::invalid();
        }
        foreach (['starts_at', 'ends_at'] as $dateKey) {
            if (isset($fields[$dateKey])) {
                $dt = DateTimeImmutable::createFromFormat('Y-m-d\TH:i:sP', (string) $fields[$dateKey]);
                if ($dt === false || $dt->format('Y-m-d\TH:i:sP') !== $fields[$dateKey]) {
                    throw self::invalid();
                }
            }
        }
    }

    public static function validateTaskTypeFields(array $fields): void
    {
        if (isset($fields['slug']) && preg_match('/\A[a-z][a-z0-9_-]{0,62}\z/', (string) $fields['slug']) !== 1) {
            throw self::invalid();
        }
    }

    public static function invalid(): TaskRuleViolation
    {
        return TaskRuleViolation::invalidInput('Invalid task input.', 'validation_failed');
    }
}
