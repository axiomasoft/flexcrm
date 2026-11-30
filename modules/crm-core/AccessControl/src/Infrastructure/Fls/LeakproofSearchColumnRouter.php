<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Infrastructure\Fls;

use FlexCrm\Modules\AccessControl\Contracts\ResolvedFieldPolicy;

final readonly class LeakproofSearchColumnRouter
{
    // The directory indexes names only. Contact channels never participate in a display-name match.
    private const array NAME_FIELDS = ['company' => 'name', 'department' => 'name', 'user' => 'full_name'];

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

    public function displayNameField(string $type): string
    {
        return self::NAME_FIELDS[$type] ?? throw AntiOracleQueryAstGuard::invalid();
    }

    public function fullTextColumn(ResolvedFieldPolicy $policy, string $type): string
    {
        $this->queries->assertField($policy, $this->displayNameField($type));

        return $type === 'user' ? 'search_vector_pii' : 'search_vector_public';
    }
}
