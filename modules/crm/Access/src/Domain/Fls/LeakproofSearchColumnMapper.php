<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Domain\Fls;

use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\Access\Contracts\SearchFieldGuard;

/**
 * Pure FLS column mapper for leakproof exact/prefix/full-text search lookups.
 */
final readonly class LeakproofSearchColumnMapper
{
    // The directory indexes names only. Contact channels never participate in a display-name match.
    private const array NAME_FIELDS = ['company' => 'name', 'department' => 'name', 'user' => 'full_name'];

    public function __construct(private SearchFieldGuard $queries) {}

    /**
     * Column and parameterized comparison for normalized exact/prefix lookups.
     *
     * @return array{sql: string, bindings: list<string>}
     */
    public function lookup(string $field, bool $prefix, string $value, ResolvedFieldPolicy $policy): array
    {
        $this->queries->assertField($policy, $field);
        $column = match ($field) {
            'email', 'contact.email' => 'email_lower',
            'phone', 'contact.phone' => 'phone_e164',
            default => $this->queries->invalidField(),
        };
        if (preg_match('/\A[\x21-\x7e]{1,254}\z/', $value) !== 1
            || ($column === 'phone_e164' && preg_match('/\A\+[0-9]{1,15}\z/', $value) !== 1)) {
            $this->queries->invalidField();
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
        return self::NAME_FIELDS[$type] ?? $this->queries->invalidField();
    }

    public function fullTextColumn(ResolvedFieldPolicy $policy, string $type): string
    {
        $this->queries->assertField($policy, $this->displayNameField($type));

        return $type === 'user' ? 'search_vector_pii' : 'search_vector_public';
    }
}
