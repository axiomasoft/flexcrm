<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Validation;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Access\Domain\Problems\AccessControlProblems;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\Access\Domain\PermissionKeyValidator;
use stdClass;

final class AccessCheckValidator
{
    public const string UUID_V7 = '/\A[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/';

    public static function check(array $input, bool $batch = false): array
    {
        self::keys($input, ['capability', 'resource_type', 'resource_id'], $batch ? [] : ['action_context', 'expected_access_epoch']);
        if (!PermissionKeyValidator::isValid($input['capability'])
            || !is_string($input['resource_type']) || preg_match('/\A[a-z][a-z0-9_]{1,47}\z/', $input['resource_type']) !== 1) {
            self::invalid();
        }
        $input['resource_id'] = self::uuidV7($input['resource_id']);
        if (array_key_exists('expected_access_epoch', $input)
            && (!is_int($input['expected_access_epoch']) || $input['expected_access_epoch'] < 1)) {
            self::invalid();
        }
        if (array_key_exists('action_context', $input)) {
            if (!$input['action_context'] instanceof stdClass) {
                self::invalid();
            }
            $action = get_object_vars($input['action_context']);
            self::keys($action, [], ['field']);
            if (array_key_exists('field', $action)) {
                $input['field'] = self::field($action['field']);
            }
            unset($input['action_context']);
        }

        return $input;
    }

    public static function batch(array $payload): array
    {
        self::keys($payload, ['checks']);
        $checks = $payload['checks'];
        if (!is_array($checks) || !array_is_list($checks) || $checks === [] || count($checks) > 200) {
            self::invalid();
        }
        $items = [];
        foreach ($checks as $item) {
            if (!$item instanceof stdClass) {
                self::invalid();
            }
            $check = get_object_vars($item);
            $ref = $check['ref_id'] ?? null;
            if (!is_string($ref) || preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/', $ref) !== 1 || isset($items[$ref])) {
                self::invalid();
            }
            unset($check['ref_id']);
            $items[$ref] = self::check($check, true);
        }

        return $items;
    }

    /** @return array{string, string} */
    public static function snapshot(array $input): array
    {
        self::keys($input, ['entity_type', 'entity_id']);
        if (!in_array($input['entity_type'], ['crm_deal', 'vertical_object'], true)) {
            self::invalid();
        }

        return [$input['entity_type'], self::uuidV7($input['entity_id'])];
    }

    public static function keys(array $input, array $required, array $optional = []): void
    {
        $keys = array_keys($input);
        if (array_diff($required, $keys) !== [] || array_diff($keys, [...$required, ...$optional]) !== []) {
            self::invalid();
        }
    }

    public static function field(mixed $name): string
    {
        if (!is_string($name) || !ResolvedFieldPolicy::validPath($name)) {
            self::invalid();
        }

        return $name;
    }

    public static function uuidV7(mixed $id): string
    {
        if (!is_string($id) || preg_match(self::UUID_V7, $id) !== 1) {
            self::invalid();
        }

        return $id;
    }

    private static function invalid(): never
    {
        throw AccessControlProblems::fromCode('validation_failed', 422);
    }
}
