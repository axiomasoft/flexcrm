<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Infrastructure\Fls;

use FlexCrm\Modules\AccessControl\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\AccessControl\Domain\FieldPolicyMode;

final readonly class LeakproofSearchColumnRouter
{
    public function __construct(private AntiOracleQueryAstGuard $queries) {}

    /** Column and parameterized comparison for normalized exact/prefix lookups. */
    public function lookup(string $field, bool $prefix, string $value, ResolvedFieldPolicy $policy): array
    {
        $this->queries->assertField($policy, $field);
        $column = match ($field) {
            'email', 'contact.email' => 'email_lower',
            'phone', 'contact.phone' => 'phone_e164',
            default => throw AntiOracleQueryAstGuard::invalid(),
        };
        if (preg_match('/\A[\x21-\x7e]{1,254}\z/', $value) !== 1
            || ($column === 'phone_e164' && preg_match('/\A\+[0-9]{1,15}\z/', $value) !== 1)) {
            throw AntiOracleQueryAstGuard::invalid();
        }
        $normalized = $column === 'email_lower' ? strtolower($value) : $value;
        if (!$prefix) {
            return ['sql' => $column.' = ?', 'bindings' => [$normalized]];
        }
        $last = strlen($normalized) - 1;
        $upper = substr($normalized, 0, $last).chr(ord($normalized[$last]) + 1);

        return ['sql' => $column.' ~>=~ ? AND '.$column.' ~<~ ?', 'bindings' => [$normalized, $upper]];
    }

    /** @param non-empty-list<string> $piiFields Every source field in the PII vector. */
    public function fullTextColumn(ResolvedFieldPolicy $policy, array $piiFields): string
    {
        if ($piiFields === []) {
            return 'search_vector_public';
        }
        foreach ($piiFields as $field) {
            $leaf = substr($field, (int) strrpos('.'.$field, '.'));
            if ($policy->mode($field)->rank() < FieldPolicyMode::ReadOnly->rank() || $policy->hasChildren($field)
                || in_array($leaf, ['salary', 'cost_price', 'margin', 'margin_pct', 'passport', 'bank_account'], true)) {
                return 'search_vector_public';
            }
        }

        return 'search_vector_pii';
    }
}
