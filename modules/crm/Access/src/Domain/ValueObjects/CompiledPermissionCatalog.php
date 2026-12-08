<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Domain\ValueObjects;

use InvalidArgumentException;

/**
 * OPcache-friendly AOT-compiled permission and role-preset catalog (`ADR-N17`, `S02`).
 * Strictly stores scalar/array data with zero closures (`Closure`).
 */
final readonly class CompiledPermissionCatalog
{
    public const string ARCHETYPE_ACCOUNT_OWNER = 'system.account_owner';
    public const string ARCHETYPE_COMPANY_ADMIN = 'system.company_admin';
    public const string ARCHETYPE_DEPARTMENT_HEAD = 'system.department_head';
    public const string ARCHETYPE_EMPLOYEE = 'system.employee';
    public const string ARCHETYPE_EXTERNAL_COLLABORATOR = 'system.external_collaborator';

    /** @var list<string> */
    public const array SYSTEM_ARCHETYPES = [
        self::ARCHETYPE_ACCOUNT_OWNER,
        self::ARCHETYPE_COMPANY_ADMIN,
        self::ARCHETYPE_DEPARTMENT_HEAD,
        self::ARCHETYPE_EMPLOYEE,
        self::ARCHETYPE_EXTERNAL_COLLABORATOR,
    ];

    /** @var array<string, array{role_code: string, name: string, scope_ceiling: string, hierarchy_rank: int}> */
    public const array ARCHETYPE_METADATA = [
        self::ARCHETYPE_ACCOUNT_OWNER => [
            'role_code' => 'system_account_owner',
            'name' => 'Account Owner',
            'scope_ceiling' => 'holding_all',
            'hierarchy_rank' => 10,
        ],
        self::ARCHETYPE_COMPANY_ADMIN => [
            'role_code' => 'system_company_admin',
            'name' => 'Company Admin',
            'scope_ceiling' => 'company',
            'hierarchy_rank' => 20,
        ],
        self::ARCHETYPE_DEPARTMENT_HEAD => [
            'role_code' => 'system_department_head',
            'name' => 'Department Head',
            'scope_ceiling' => 'department_tree',
            'hierarchy_rank' => 40,
        ],
        self::ARCHETYPE_EMPLOYEE => [
            'role_code' => 'system_employee',
            'name' => 'Standard Employee',
            'scope_ceiling' => 'coassignee',
            'hierarchy_rank' => 80,
        ],
        self::ARCHETYPE_EXTERNAL_COLLABORATOR => [
            'role_code' => 'system_external_collaborator',
            'name' => 'External Collaborator',
            'scope_ceiling' => 'own',
            'hierarchy_rank' => 95,
        ],
    ];

    /** @var array<string, string> */
    public const array SLUG_TO_ARCHETYPE = [
        'system_account_owner' => self::ARCHETYPE_ACCOUNT_OWNER,
        'system_company_admin' => self::ARCHETYPE_COMPANY_ADMIN,
        'system_department_head' => self::ARCHETYPE_DEPARTMENT_HEAD,
        'system_employee' => self::ARCHETYPE_EMPLOYEE,
        'system_external_collaborator' => self::ARCHETYPE_EXTERNAL_COLLABORATOR,
        'system.account_owner' => self::ARCHETYPE_ACCOUNT_OWNER,
        'system.company_admin' => self::ARCHETYPE_COMPANY_ADMIN,
        'system.department_head' => self::ARCHETYPE_DEPARTMENT_HEAD,
        'system.employee' => self::ARCHETYPE_EMPLOYEE,
        'system.external_collaborator' => self::ARCHETYPE_EXTERNAL_COLLABORATOR,
        'member' => self::ARCHETYPE_EMPLOYEE,
        'manager' => self::ARCHETYPE_DEPARTMENT_HEAD,
    ];

    /**
     * @param array<string, CompiledPermissionEntry> $permissions Keyed by canonical permission key
     * @param array<string, array{
     *     preset_key: string,
     *     role_code: string,
     *     name: string,
     *     target_archetype: ?string,
     *     required_app_slot: ?string,
     *     requires_app_seat: bool,
     *     scope_ceiling: string,
     *     hierarchy_rank: int,
     *     assign_by_default: bool,
     *     permission_keys: list<string>,
     *     grants: array<string, array{data_scope: string, field_policy: array<string, mixed>}>,
     *     preset_hash: string
     * }> $presets Keyed by preset key
     * @param array<string, string> $legacyAliasMap legacyAlias => canonical permission key
     */
    public function __construct(
        public string $catalogSha256,
        public string $epochTag,
        public array $permissions,
        public array $presets,
        public array $legacyAliasMap = [],
    ) {}

    public function get(string $key): ?CompiledPermissionEntry
    {
        return $this->permissions[$key] ?? null;
    }

    public function entryForKeyOrAlias(string $key): ?CompiledPermissionEntry
    {
        $canonical = $this->resolveAlias($key);
        return $canonical === null ? null : $this->permissions[$canonical];
    }

    /** @return list<string> Equivalent spellings explicitly declared by the owning module. */
    public function keysFor(string $requested): array
    {
        $entry = $this->entryForKeyOrAlias($requested);
        return $entry === null ? [$requested] : array_values(array_unique([$requested, $entry->key, ...$entry->legacyAliases]));
    }

    /** Resolve the exact stored authority, including its scope and field policy. */
    public function storedGrantKey(string $requested, array $grants, array $departments): ?string
    {
        $selected = null;
        foreach ($this->keysFor($requested) as $candidate) {
            if (!isset($grants[$candidate])) {
                continue;
            }
            if ($selected !== null && ($grants[$selected] !== $grants[$candidate]
                || ($departments[$selected] ?? []) !== ($departments[$candidate] ?? []))) {
                // Inconsistent old/new records cannot be combined into a more permissive grant.
                return null;
            }
            $selected ??= $candidate;
        }

        return $selected;
    }

    public function resolveAlias(string $keyOrAlias): ?string
    {
        if (isset($this->permissions[$keyOrAlias])) {
            return $keyOrAlias;
        }

        return $this->legacyAliasMap[$keyOrAlias] ?? null;
    }

    /**
     * @return list<CompiledPermissionEntry>
     */
    public function allPermissions(): array
    {
        return array_values($this->permissions);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $serializedPermissions = [];
        foreach ($this->permissions as $key => $entry) {
            $serializedPermissions[$key] = $entry->toArray();
        }

        return [
            'schema_version' => 1,
            'catalog_sha256' => $this->catalogSha256,
            'epoch_tag' => $this->epochTag,
            'permissions' => $serializedPermissions,
            'presets' => $this->presets,
            'legacy_aliases' => $this->legacyAliasMap,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $sha = (string) ($data['catalog_sha256'] ?? '');
        if ($sha === '') {
            throw new InvalidArgumentException('Compiled permission catalog missing catalog_sha256.');
        }

        $permissions = [];
        $rawPermissions = $data['permissions'] ?? [];
        if (is_array($rawPermissions)) {
            foreach ($rawPermissions as $key => $item) {
                if (is_array($item)) {
                    $entry = CompiledPermissionEntry::fromArray($item);
                    $permissions[(string) $key] = $entry;
                }
            }
        }

        /** @var array<string, array{preset_key: string, role_code: string, name: string, target_archetype: ?string, required_app_slot: ?string, requires_app_seat: bool, scope_ceiling: string, hierarchy_rank: int, assign_by_default: bool, permission_keys: list<string>, grants: array<string, array{data_scope: string, field_policy: array<string, mixed>}>, preset_hash: string}> $presets */
        $presets = is_array($data['presets'] ?? null) ? $data['presets'] : [];

        /** @var array<string, string> $aliases */
        $aliases = is_array($data['legacy_aliases'] ?? null) ? $data['legacy_aliases'] : [];

        return new self(
            catalogSha256: $sha,
            epochTag: (string) ($data['epoch_tag'] ?? substr($sha, 0, 16)),
            permissions: $permissions,
            presets: $presets,
            legacyAliasMap: $aliases,
        );
    }

    public static function fromPhpFile(string $path): self
    {
        if (!is_file($path)) {
            throw new InvalidArgumentException(sprintf('Compiled permission catalog cache file "%s" does not exist.', $path));
        }

        $loaded = require $path;
        if (!is_array($loaded)) {
            throw new InvalidArgumentException(sprintf('Compiled permission catalog "%s" must return an array.', $path));
        }

        /** @var array<string, mixed> $loaded */
        return self::fromArray($loaded);
    }
}
