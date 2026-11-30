<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Infrastructure\Fls;

use FlexChassis\Wire\WireError;
use FlexCrm\Modules\AccessControl\Contracts\FieldPolicyEnforcerPort;
use FlexCrm\Modules\AccessControl\Contracts\FieldPolicyMode;
use FlexCrm\Modules\AccessControl\Contracts\ResolvedFieldPolicy;
use InvalidArgumentException;

final readonly class FieldPolicyEnforcer implements FieldPolicyEnforcerPort
{
    private const array AI_RESTRICTED = ['salary', 'cost_price', 'margin', 'margin_pct', 'passport', 'bank_account'];

    public function __construct(private AntiOracleQueryAstGuard $queries) {}

    public function assertWrite(ResolvedFieldPolicy $policy, array $input): void
    {
        $this->checkWrite($policy, $input, '');
    }

    public function assertQuery(ResolvedFieldPolicy $policy, array $query): void
    {
        $this->queries->assertAllowed($policy, $query);
    }

    public function projectRead(ResolvedFieldPolicy $policy, array $record): array
    {
        return $this->project($policy, $record, '', false);
    }

    public function redactForAi(ResolvedFieldPolicy $policy, array $record): array
    {
        return $this->project($policy, $record, '', true);
    }

    private function checkWrite(ResolvedFieldPolicy $policy, array $input, string $prefix): void
    {
        foreach ($input as $key => $value) {
            $path = $this->path($prefix, $key);
            $rule = $policy->rules[$path] ?? null;
            $hasChildren = $path !== '' && $policy->hasChildren($path);
            $structural = $rule === null && $hasChildren && is_array($value) && $value !== [];
            if ($hasChildren && !is_array($value)) {
                throw self::writeDenied();
            }
            if ($path === '' || (!$structural && ($rule['mode'] ?? null) !== FieldPolicyMode::ReadWrite)) {
                throw self::writeDenied();
            }
            if (isset($rule['cap'])) {
                try {
                    $amount = ResolvedFieldPolicy::decimal($value);
                } catch (InvalidArgumentException) {
                    throw self::writeDenied();
                }
                if ($amount->isGreaterThan($rule['cap'])) {
                    throw self::writeDenied();
                }
            }
            if (is_array($value)) {
                $this->checkWrite($policy, $value, $path);
            } elseif (is_object($value) || is_resource($value) || is_float($value)) {
                throw self::writeDenied();
            }
        }
    }

    private function project(ResolvedFieldPolicy $policy, array $record, string $prefix, bool $ai): array
    {
        $output = [];
        foreach ($record as $key => $value) {
            $path = $this->path($prefix, $key);
            if ($path === '' || ($ai && is_string($key) && in_array(strtolower($key), self::AI_RESTRICTED, true))) {
                continue;
            }
            $mode = $policy->mode($path);
            if ($mode === FieldPolicyMode::Hidden) {
                // A structural container may have declared children without a rule of its own.
                if (!isset($policy->rules[$path]) && is_array($value) && $policy->hasChildren($path)) {
                    $children = $this->project($policy, $value, $path, $ai);
                    if ($children !== []) {
                        $output[$key] = $children;
                    }
                }
                continue;
            }
            if ($mode === FieldPolicyMode::Masked) {
                $output[$key] = $this->mask($value, $policy->rules[$path]['mask']);
            } elseif (is_array($value)) {
                $output[$key] = $this->project($policy, $value, $path, $ai);
            } elseif (($value === null || is_scalar($value)) && !$policy->hasChildren($path)) {
                $output[$key] = $value;
            }
        }

        return array_is_list($record) ? array_values($output) : $output;
    }

    private function path(string $prefix, string|int $key): string
    {
        if (is_int($key)) {
            return $prefix;
        }
        if (str_contains($key, '.') || !ResolvedFieldPolicy::validPath($key)) {
            return '';
        }

        return $prefix === '' ? $key : $prefix.'.'.$key;
    }

    private function mask(mixed $value, string $strategy): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            return '***';
        }
        if ($strategy === 'email_domain') {
            return preg_match('/\A[^@\s]+@([a-z0-9.-]+)\z/i', $value, $parts) === 1 ? '***@'.strtolower($parts[1]) : '***';
        }
        $digits = preg_replace('/[^0-9]/', '', $value);
        $length = $strategy === 'phone_last4' ? 4 : 3;

        return strlen($digits) > $length ? '***'.substr($digits, -$length) : '***';
    }

    private static function writeDenied(): WireError
    {
        return new WireError('field_write_forbidden', 403, 'The requested field cannot be written.');
    }
}
