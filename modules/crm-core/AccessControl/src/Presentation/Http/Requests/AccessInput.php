<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Presentation\Http\Requests;

use FlexChassis\Wire\WireError;
use FlexCrm\Modules\AccessControl\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\AccessControl\Domain\DataScope;
use FlexCrm\Modules\AccessControl\Domain\PermissionKeyValidator;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgRequest;
use Illuminate\Http\Request;
use stdClass;

final class AccessInput
{
    public static function check(array $input, bool $batch = false): array
    {
        self::keys($input, ['capability', 'resource_type', 'resource_id'], $batch ? [] : ['action_context', 'expected_access_epoch']);
        if (!PermissionKeyValidator::isValid($input['capability'])
            || !is_string($input['resource_type']) || preg_match('/\A[a-z][a-z0-9_]{1,47}\z/', $input['resource_type']) !== 1) {
            self::invalid();
        }
        $input['resource_id'] = OrgRequest::id($input['resource_id']);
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

    public static function snapshot(array $input): array
    {
        self::keys($input, ['entity_type', 'entity_id']);
        if (!in_array($input['entity_type'], ['crm_deal', 'vertical_object'], true)) {
            self::invalid();
        }

        return [$input['entity_type'], OrgRequest::id($input['entity_id'])];
    }

    public static function mutation(Request $request, string $operation): array
    {
        $input = get_object_vars(json_decode(OrgRequest::body($request), flags: JSON_THROW_ON_ERROR));
        switch ($operation) {
            case 'clone':
                self::keys($input, ['code', 'name'], ['scope_ceiling']);
                if (!is_string($input['code']) || preg_match('/\A[a-z][a-z0-9_]{1,63}\z/', $input['code']) !== 1
                    || !is_string($input['name']) || trim($input['name']) === '' || mb_strlen($input['name']) > 160) {
                    self::invalid();
                }
                break;
            case 'permissions':
                self::keys($input, ['permissions'], ['scope_ceiling']);
                if (!is_array($input['permissions']) || !array_is_list($input['permissions']) || count($input['permissions']) > 500) {
                    self::invalid();
                }
                $permissions = [];
                foreach ($input['permissions'] as $grant) {
                    $permission = self::permission($grant);
                    if (isset($permissions[$permission['permission_key']])) {
                        self::invalid();
                    }
                    $permissions[$permission['permission_key']] = $permission;
                }
                $input['permissions'] = array_values($permissions);
                break;
            case 'grant':
                self::keys($input, ['role_id', 'user_id'], ['department_id', 'is_default']);
                OrgRequest::id($input['role_id']);
                OrgRequest::id($input['user_id']);
                if (isset($input['department_id'])) {
                    OrgRequest::id($input['department_id']);
                }
                if (array_key_exists('is_default', $input) && !is_bool($input['is_default'])) {
                    self::invalid();
                }
                break;
            case 'switch':
                self::keys($input, ['company_id', 'role_id']);
                OrgRequest::id($input['company_id']);
                OrgRequest::id($input['role_id']);
                break;
            case 'archive':
            case 'revoke':
                self::keys($input, []);
                break;
            default:
                throw new \LogicException('Unknown access mutation.');
        }
        if (array_key_exists('scope_ceiling', $input)) {
            self::scope($input['scope_ceiling']);
        }

        return $input;
    }

    private static function permission(mixed $raw): array
    {
        if (!$raw instanceof stdClass) {
            self::invalid();
        }
        $input = get_object_vars($raw);
        self::keys($input, ['permission_key', 'data_scope'], ['effect', 'stage_scope', 'condition', 'field_policy']);
        if (!PermissionKeyValidator::isValid($input['permission_key']) || preg_match('/\A[a-z][a-z0-9_]{0,47}(?:\.[a-z0-9_]+){1,4}\z/', $input['permission_key']) !== 1
            || (array_key_exists('effect', $input) && !in_array($input['effect'], ['allow', 'deny'], true))) {
            self::invalid();
        }
        $parts = explode('.', $input['permission_key']);
        array_shift($parts);
        $action = array_pop($parts);
        if (strlen($action) > 48 || strlen(implode('.', $parts)) > 64) {
            self::invalid();
        }
        self::scope($input['data_scope']);
        $input['effect'] ??= 'allow';
        foreach (['stage_scope', 'condition', 'field_policy'] as $field) {
            if (array_key_exists($field, $input) && !$input[$field] instanceof stdClass) {
                self::invalid();
            }
            $input[$field] = isset($input[$field]) ? json_decode(json_encode($input[$field], JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR) : [];
        }
        self::fieldPolicy($input['field_policy']);
        self::conditions($input['condition']);
        self::stages($input['stage_scope']);

        return $input;
    }

    private static function fieldPolicy(array $policy): void
    {
        self::keys($policy, [], ['version', 'default_mode', 'fields', 'patterns', 'explicit_deny']);
        if (($policy['version'] ?? 1) !== 1 || !is_array($policy['fields'] ?? []) || !is_array($policy['patterns'] ?? [])
            || !is_array($policy['explicit_deny'] ?? [])) {
            self::invalid();
        }
        $paths = ['access_policy_default_probe'];
        foreach ($policy['fields'] ?? [] as $name => $rule) {
            $paths[] = self::field($name);
            self::rule($rule);
        }
        foreach ($policy['explicit_deny'] ?? [] as $name) {
            self::field($name);
        }
        foreach ($policy['patterns'] ?? [] as $rule) {
            if (!is_array($rule) || !is_string($rule['glob'] ?? null)
                || preg_match('/\A[a-zA-Z0-9_.*?]{1,255}\z/', $rule['glob']) !== 1) {
                self::invalid();
            }
            unset($rule['glob']);
            self::rule($rule);
        }
        try {
            ResolvedFieldPolicy::resolve($paths, $policy);
            ResolvedFieldPolicy::resolve(['probe'], ['default_mode' => $policy['default_mode'] ?? 'hidden']);
        } catch (\InvalidArgumentException) {
            self::invalid();
        }
    }

    private static function rule(mixed $rule): void
    {
        if (!is_array($rule)) {
            self::invalid();
        }
        self::keys($rule, ['mode'], ['mask_strategy', 'max_write_value']);
        try {
            ResolvedFieldPolicy::resolve(['probe'], ['fields' => ['probe' => $rule]]);
        } catch (\InvalidArgumentException) {
            self::invalid();
        }
    }

    private static function conditions(array $conditions): void
    {
        self::keys($conditions, [], ['dept_membership_filter', 'include_member_of_group', 'task_accept_author_or_perm',
            'requires_ack', 'tree_from_all_memberships', 'task_assignee_only', 'task_accept_author_only', 'publisher_not_editor']);
        foreach ($conditions as $key => $value) {
            if ($key === 'dept_membership_filter' ? !in_array($value, ['lead_only', 'primary_only', 'any_membership'], true) : !is_bool($value)) {
                self::invalid();
            }
        }
    }

    private static function stages(array $stages): void
    {
        self::keys($stages, [], ['pipelines', 'default']);
        if (!is_array($stages['pipelines'] ?? [])) {
            self::invalid();
        }
        foreach ($stages['pipelines'] ?? [] as $id => $stage) {
            OrgRequest::id($id);
            self::stageRule($stage);
        }
        if (array_key_exists('default', $stages)) {
            self::stageRule($stages['default']);
        }
    }

    private static function stageRule(mixed $stage): void
    {
        if (!is_array($stage)) {
            self::invalid();
        }
        self::keys($stage, ['visible_stages', 'move_transitions']);
        self::stageNames($stage['visible_stages']);
        if (!is_array($stage['move_transitions'])) {
            self::invalid();
        }
        foreach ($stage['move_transitions'] as $from => $to) {
            self::stageNames([$from]);
            self::stageNames($to);
        }
    }

    private static function stageNames(mixed $names): void
    {
        if (!is_array($names) || !array_is_list($names)) {
            self::invalid();
        }
        foreach ($names as $name) {
            if (!is_string($name) || preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $name) !== 1) {
                self::invalid();
            }
        }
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

    private static function scope(mixed $value): void
    {
        if (!is_string($value) || DataScope::tryFrom($value) === null) {
            self::invalid();
        }
    }

    private static function invalid(): never
    {
        throw new WireError('validation_failed', 422, 'The access request has invalid fields.');
    }
}
