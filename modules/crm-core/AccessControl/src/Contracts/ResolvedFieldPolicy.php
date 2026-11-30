<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Contracts;

use Brick\Math\BigDecimal;
use FlexCrm\Modules\AccessControl\Domain\FieldPolicyMode;
use InvalidArgumentException;

final readonly class ResolvedFieldPolicy
{
    /** @param array<string, array{mode: FieldPolicyMode, mask?: string, cap?: BigDecimal}> $rules */
    private function __construct(public array $rules) {}

    /** @param list<string> $schema */
    public static function resolve(array $schema, array $definition): self
    {
        $rules = [];
        foreach ($schema as $field) {
            if (!self::validPath($field)) {
                throw new InvalidArgumentException('Invalid field schema path.');
            }
            $rules[$field] = self::resolveRule($field, $definition);
        }

        return self::fromRules($rules);
    }

    /** @param array<string, array{mode: FieldPolicyMode, mask?: string, cap?: BigDecimal}> $rules */
    public static function fromRules(array $rules): self
    {
        foreach ($rules as $field => $rule) {
            $segments = explode('.', $field);
            array_pop($segments);
            while ($segments !== []) {
                $parent = implode('.', $segments);
                if (isset($rules[$parent]) && $rules[$parent]['mode']->rank() < FieldPolicyMode::ReadOnly->rank()) {
                    $rules[$field] = ['mode' => FieldPolicyMode::Hidden];
                    break;
                }
                array_pop($segments);
            }
        }

        return new self($rules);
    }

    public function mode(string $field): FieldPolicyMode
    {
        return $this->rules[$field]['mode'] ?? FieldPolicyMode::Hidden;
    }

    public function hasChildren(string $path): bool
    {
        foreach ($this->rules as $field => $_) {
            if (str_starts_with($field, $path.'.')) {
                return true;
            }
        }

        return false;
    }

    public static function validPath(string $field): bool
    {
        return strlen($field) <= 255 && preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*(?:\.[a-zA-Z_][a-zA-Z0-9_]*)*\z/', $field) === 1;
    }

    private static function resolveRule(string $field, array $definition): array
    {
        $fields = $definition['fields'] ?? [];
        $denied = $definition['explicit_deny'] ?? [];
        $patterns = $definition['patterns'] ?? [];
        if (!is_array($fields) || !is_array($denied) || !is_array($patterns)) {
            throw new InvalidArgumentException('Invalid field policy definition.');
        }
        foreach ($denied as $path) {
            if (!is_string($path) || !self::validPath($path)) {
                throw new InvalidArgumentException('Invalid field policy deny path.');
            }
            if ($field === $path || str_starts_with($field, $path.'.')) {
                return ['mode' => FieldPolicyMode::Hidden];
            }
        }
        $matched = null;
        foreach ($patterns as $pattern) {
            if (!is_array($pattern) || !is_string($pattern['glob'] ?? null)) {
                throw new InvalidArgumentException('Invalid field policy pattern.');
            }
            if (fnmatch($pattern['glob'], $field, FNM_NOESCAPE)) {
                $rule = self::parseRule($pattern);
                $matched = $matched === null ? $rule : self::intersectRules($matched, $rule);
            }
        }
        if (array_key_exists($field, $fields)) {
            $explicit = self::parseRule($fields[$field]);

            return $matched === null ? $explicit : self::intersectRules($matched, $explicit);
        }

        return $matched ?? self::parseRule(['mode' => $definition['default_mode'] ?? 'hidden']);
    }

    private static function parseRule(array $rule): array
    {
        $mode = is_string($rule['mode'] ?? null) ? FieldPolicyMode::tryFrom($rule['mode']) : null;
        if ($mode === null) {
            throw new InvalidArgumentException('Invalid field policy mode.');
        }
        $result = ['mode' => $mode];
        if ($mode === FieldPolicyMode::Masked) {
            $mask = $rule['mask_strategy'] ?? null;
            if (!in_array($mask, ['phone_last4', 'email_domain', 'inn_tail'], true)) {
                throw new InvalidArgumentException('Invalid field mask.');
            }
            $result['mask'] = $mask;
        }
        if (array_key_exists('max_write_value', $rule)) {
            $result['cap'] = self::decimal($rule['max_write_value']);
        }

        return $result;
    }

    public static function decimal(mixed $value): BigDecimal
    {
        if ((!is_int($value) && !is_string($value)) || strlen((string) $value) > 128
            || preg_match('/\A-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?\z/', (string) $value) !== 1) {
            throw new InvalidArgumentException('Expected an exact decimal.');
        }

        return BigDecimal::of($value);
    }

    public static function intersectRules(array $left, array $right): array
    {
        $mode = $left['mode']->rank() <= $right['mode']->rank() ? $left['mode'] : $right['mode'];
        $rule = ['mode' => $mode];
        if ($mode === FieldPolicyMode::Masked) {
            $mask = $left['mask'] ?? $right['mask'] ?? null;
            if ($mask === null || (($left['mask'] ?? $mask) !== ($right['mask'] ?? $mask))) {
                return ['mode' => FieldPolicyMode::Hidden];
            }
            $rule['mask'] = $mask;
        }
        if ($mode === FieldPolicyMode::ReadWrite) {
            $cap = $left['cap'] ?? $right['cap'] ?? null;
            if ($cap !== null) {
                $rule['cap'] = isset($right['cap']) && $right['cap']->isLessThan($cap) ? $right['cap'] : $cap;
            }
        }

        return $rule;
    }
}
