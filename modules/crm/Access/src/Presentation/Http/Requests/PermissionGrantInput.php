<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Presentation\Http\Requests;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Access\Domain\Problems\AccessControlProblems;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\Access\Domain\DataScope;
use FlexCrm\Modules\Access\Domain\PermissionKeyValidator;
use InvalidArgumentException;
use stdClass;

final class PermissionGrantInput
{
    public static function parse(mixed $raw): array
    {
        if (!$raw instanceof stdClass) {
            self::invalid();
        }
        $input = get_object_vars($raw);
        AccessCheckInput::keys($input, ['permission_key', 'data_scope'], ['effect', 'stage_scope', 'condition', 'field_policy']);
        if (!PermissionKeyValidator::isValid($input['permission_key'])
            || preg_match('/\A[a-z][a-z0-9_]{0,47}(?:\.[a-z0-9_]+){1,4}\z/', $input['permission_key']) !== 1
            || (array_key_exists('effect', $input) && !in_array($input['effect'], ['allow', 'deny'], true))) {
            self::invalid();
        }
        $parts = explode('.', $input['permission_key']);
        array_shift($parts);
        $action = array_pop($parts);
        if (strlen($action) > 48 || strlen(implode('.', $parts)) > 64) {
            self::invalid();
        }
        self::assertScope($input['data_scope']);
        $input['effect'] ??= 'allow';
        foreach (['stage_scope', 'condition', 'field_policy'] as $field) {
            if (array_key_exists($field, $input) && !$input[$field] instanceof stdClass) {
                self::invalid();
            }
            $input[$field] = isset($input[$field])
                ? json_decode(json_encode($input[$field], JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR)
                : [];
        }
        self::validateFieldPolicy($input['field_policy']);
        self::validateConditions($input['condition']);
        StageScopeInput::validate($input['stage_scope']);

        return $input;
    }

    public static function assertScope(mixed $value): void
    {
        if (!is_string($value) || DataScope::tryFrom($value) === null) {
            self::invalid();
        }
    }

    private static function validateFieldPolicy(array $policy): void
    {
        AccessCheckInput::keys($policy, [], ['version', 'default_mode', 'fields', 'patterns', 'explicit_deny']);
        if (($policy['version'] ?? 1) !== 1 || !is_array($policy['fields'] ?? [])
            || !is_array($policy['patterns'] ?? []) || !is_array($policy['explicit_deny'] ?? [])) {
            self::invalid();
        }
        $paths = ['access_policy_default_probe'];
        foreach ($policy['fields'] ?? [] as $name => $rule) {
            $paths[] = AccessCheckInput::field($name);
            self::validateFieldRule($rule);
        }
        foreach ($policy['explicit_deny'] ?? [] as $name) {
            AccessCheckInput::field($name);
        }
        foreach ($policy['patterns'] ?? [] as $rule) {
            if (!is_array($rule) || !is_string($rule['glob'] ?? null)
                || preg_match('/\A[a-zA-Z0-9_.*?]{1,255}\z/', $rule['glob']) !== 1) {
                self::invalid();
            }
            unset($rule['glob']);
            self::validateFieldRule($rule);
        }
        try {
            ResolvedFieldPolicy::resolve($paths, $policy);
            ResolvedFieldPolicy::resolve(['probe'], ['default_mode' => $policy['default_mode'] ?? 'hidden']);
        } catch (InvalidArgumentException) {
            self::invalid();
        }
    }

    private static function validateFieldRule(mixed $rule): void
    {
        if (!is_array($rule)) {
            self::invalid();
        }
        AccessCheckInput::keys($rule, ['mode'], ['mask_strategy', 'max_write_value']);
        try {
            ResolvedFieldPolicy::resolve(['probe'], ['fields' => ['probe' => $rule]]);
        } catch (InvalidArgumentException) {
            self::invalid();
        }
    }

    private static function validateConditions(array $conditions): void
    {
        AccessCheckInput::keys($conditions, [], [
            'dept_membership_filter', 'include_member_of_group', 'task_accept_author_or_perm',
            'requires_ack', 'tree_from_all_memberships', 'task_assignee_only', 'task_accept_author_only', 'publisher_not_editor',
        ]);
        foreach ($conditions as $key => $value) {
            if ($key === 'dept_membership_filter' ? !in_array($value, ['lead_only', 'primary_only', 'any_membership'], true) : !is_bool($value)) {
                self::invalid();
            }
        }
    }

    private static function invalid(): never
    {
        throw AccessControlProblems::fromCode('validation_failed', 422);
    }
}
