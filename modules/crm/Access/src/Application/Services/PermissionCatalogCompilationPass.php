<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Services;

use FlexCrm\Modules\Organization\Contracts\MemberAuthority;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Access\Domain\DataScope;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionCatalog;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionEntry;
use FlexCrm\Sdk\Access\PermissionCatalogContributor;
use FlexCrm\Sdk\Access\PermissionDefinition;
use FlexCrm\Sdk\Access\RolePresetGrant;
use ReflectionClass;

/**
 * Compile-time pass validating and compiling pluggable `PermissionCatalogContributor`s
 * into an immutable OPcache-ready {@see CompiledPermissionCatalog} (`ADR-N17`, `S02`, `S15`).
 */
final readonly class PermissionCatalogCompilationPass
{
    private const string PRODUCT_KEY_PATTERN = '/\A[a-z][a-z0-9_]{1,31}\.[a-z][a-z0-9_]{1,31}\.[a-z][a-z0-9_]{1,31}\z/';
    private const string WIRE_KEY_PATTERN = '/\Awire\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\z/';
    private const string WEBHOOK_KEY_PATTERN = '/\Awebhooks\.[a-z][a-z0-9_]*\.(?:inbound|outbound)\z/';
    private const string TARIFF_SLOT_PATTERN = '/\A(?:plan:base|app:[a-z0-9_]+|addon:[a-z0-9_]+|pack:[a-z0-9_]+)\z/';
    private const string BANNED_LEGACY_PREFIX_PATTERN = '/\A(?:wsp|tsk|mkg|att|c[n]s|soc|sp|proc|cal|crm\.crm|comms|ntf|office_files|hotel)\./';

    /** @var list<string> */
    private const array NON_GRANTABLE_AI_SENSITIVE_KEYS = [
        'agents.pii_map.audit',
    ];

    public function __construct(
        private JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
    ) {}

    /**
     * @param iterable<PermissionCatalogContributor> $contributors
     * @param array<string, mixed> $moduleDomainOwnershipMap
     */
    #[\NoDiscard]
    public function compile(
        iterable $contributors,
        array $moduleDomainOwnershipMap,
    ): CompiledPermissionCatalog {
        $ownershipIndex = $this->normalizeOwnershipMap($moduleDomainOwnershipMap);

        /** @var array<string, CompiledPermissionEntry> $entries */
        $entries = [];
        /** @var array<string, string> $seenKeys */
        $seenKeys = [];
        /** @var array<string, string> $legacyAliasMap */
        $legacyAliasMap = [];
        /** @var list<array{contributor: PermissionCatalogContributor, module: string, grants: list<RolePresetGrant>, presetMeta: array<string, array<string, mixed>>}> $collectedPresets */
        $collectedPresets = [];

        foreach ($contributors as $contributor) {
            if (!$contributor instanceof PermissionCatalogContributor) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'access.catalog_invalid_contributor',
                    detail: 'All permission catalog contributors must implement FlexCrm\Sdk\Access\PermissionCatalogContributor.',
                );
            }

            $contributorClass = $contributor::class;
            $ownership = $this->resolveOwnershipForContributor($contributorClass, $ownershipIndex);
            $permMeta = method_exists($contributor, 'permissionMetadata')
                ? $contributor->permissionMetadata()
                : [];
            $presetMeta = method_exists($contributor, 'presetMetadata')
                ? $contributor->presetMetadata()
                : [];

            foreach ($contributor->permissions() as $definition) {
                if (!$definition instanceof PermissionDefinition) {
                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'access.catalog_invalid_permission_definition',
                        detail: sprintf('Contributor "%s" yielded a non-PermissionDefinition value.', $contributorClass),
                    );
                }

                $meta = is_array($permMeta[$definition->key] ?? null) ? $permMeta[$definition->key] : [];
                $entry = $this->validateAndBuildEntry(
                    definition: $definition,
                    meta: $meta,
                    ownership: $ownership,
                    contributorClass: $contributorClass,
                );

                if (isset($seenKeys[$entry->key]) || isset($legacyAliasMap[$entry->key])) {
                    throw new DomainProblem(
                        category: ProblemCategory::Conflict,
                        errorCode: 'access.catalog_permission_collision',
                        detail: sprintf(
                            'Permission key "%s" collides between "%s" and "%s".',
                            $entry->key,
                            $seenKeys[$entry->key] ?? $legacyAliasMap[$entry->key],
                            $contributorClass,
                        ),
                    );
                }

                foreach ($entry->legacyAliases as $alias) {
                    if (isset($seenKeys[$alias]) || isset($legacyAliasMap[$alias])) {
                        throw new DomainProblem(
                            category: ProblemCategory::Conflict,
                            errorCode: 'access.catalog_permission_collision',
                            detail: sprintf(
                                'Legacy permission alias "%s" on "%s" collides with an existing key or alias.',
                                $alias,
                                $entry->key,
                            ),
                        );
                    }
                    $legacyAliasMap[$alias] = $entry->key;
                }

                $seenKeys[$entry->key] = $contributorClass;
                $entries[$entry->key] = $entry;
            }

            $grants = $contributor->rolePresetGrants();
            if ($grants !== []) {
                $collectedPresets[] = [
                    'contributor' => $contributor,
                    'module' => $ownership['module'],
                    'grants' => $grants,
                    'presetMeta' => is_array($presetMeta) ? $presetMeta : [],
                ];
            }
        }

        ksort($entries, SORT_STRING);
        ksort($legacyAliasMap, SORT_STRING);

        $presets = $this->compilePresets($collectedPresets, $entries);

        $canonicalPayload = [
            'schema_version' => 1,
            'permissions' => array_map(static fn (CompiledPermissionEntry $e): array => $e->toArray(), $entries),
            'presets' => $presets,
            'legacy_aliases' => $legacyAliasMap,
        ];

        $canonicalJson = $this->canonicalizer->canonicalizeValue($canonicalPayload, zeroFloat: true);
        $catalogSha256 = hash('sha256', $canonicalJson);

        return new CompiledPermissionCatalog(
            catalogSha256: $catalogSha256,
            epochTag: substr($catalogSha256, 0, 16),
            permissions: $entries,
            presets: $presets,
            legacyAliasMap: $legacyAliasMap,
        );
    }

    /**
     * @param array<string, mixed> $meta
     * @param array{module: string, domains: list<string>, legacy_domains?: list<string>, is_core_crm: bool} $ownership
     */
    private function validateAndBuildEntry(
        PermissionDefinition $definition,
        array $meta,
        array $ownership,
        string $contributorClass,
    ): CompiledPermissionEntry {
        $key = $definition->key;
        $segments = explode('.', $key);
        $domain = $segments[0];

        if ($domain !== $definition->domain) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'access.catalog_invalid_permission_key',
                detail: sprintf('Permission "%s" domain "%s" does not match its first segment.', $key, $definition->domain),
            );
        }

        // Invariant 5 & 6: Ban ai.* and legacy prefixes as primary permission keys.
        if ($domain === 'ai' || preg_match(self::BANNED_LEGACY_PREFIX_PATTERN, $key) === 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'access.catalog_invalid_permission_key',
                detail: sprintf('Permission key "%s" uses a forbidden ai.* or legacy prefix.', $key),
            );
        }

        $isInfra = $domain === 'wire' || $domain === 'webhooks';
        if ($isInfra) {
            if (preg_match(self::WIRE_KEY_PATTERN, $key) !== 1 && preg_match(self::WEBHOOK_KEY_PATTERN, $key) !== 1) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'access.catalog_invalid_permission_key',
                    detail: sprintf('Infrastructure permission key "%s" violates NL-KEY-011 grammar.', $key),
                );
            }
        } elseif (preg_match(self::PRODUCT_KEY_PATTERN, $key) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'access.catalog_invalid_permission_key',
                detail: sprintf('Product permission key "%s" must match <domain>.<resource>.<action> (3 segments <= 32 chars).', $key),
            );
        }

        // Invariant 3: Domain ownership (S15).
        // Module-owned Wire capabilities are named wire.<owned domain>.<action>.
        $ownsDomain = in_array($domain, $ownership['domains'], true)
            || ($domain === 'wire' && in_array($segments[1], $ownership['domains'], true));
        if (!$ownsDomain) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'access.catalog_domain_ownership_violation',
                detail: sprintf(
                    'Contributor "%s" (%s) cannot declare permission "%s" for unowned domain "%s".',
                    $contributorClass,
                    $ownership['module'],
                    $key,
                    $domain,
                ),
            );
        }

        // Invariant 5: Infrastructure & non-grantable AI keys cannot be grantable to custom roles.
        $grantable = array_key_exists('grantable_to_custom_roles', $meta)
            ? (bool) $meta['grantable_to_custom_roles']
            : !$isInfra && !in_array($key, self::NON_GRANTABLE_AI_SENSITIVE_KEYS, true);

        if ($isInfra && $grantable) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'access.catalog_infra_permission_not_grantable',
                detail: sprintf('Infrastructure permission "%s" must have grantableToCustomRoles = false.', $key),
            );
        }

        if (in_array($key, self::NON_GRANTABLE_AI_SENSITIVE_KEYS, true)) {
            $grantable = false;
        }

        // Invariant 4: Tariff slot & AppSeat invariant (CF-12).
        $tariffSlot = is_string($meta['tariff_slot'] ?? null)
            ? $meta['tariff_slot']
            : ($definition->requiredAppSlot ?? 'plan:base');

        if (preg_match(self::TARIFF_SLOT_PATTERN, $tariffSlot) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'access.catalog_invalid_app_seat_slot',
                detail: sprintf('Permission "%s" declares invalid tariffSlot "%s".', $key, $tariffSlot),
            );
        }

        $requiresAppSeat = array_key_exists('requires_app_seat', $meta)
            ? (bool) $meta['requires_app_seat']
            : str_starts_with($tariffSlot, 'app:');

        if ($requiresAppSeat && !str_starts_with($tariffSlot, 'app:')) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'access.catalog_invalid_app_seat_slot',
                detail: sprintf(
                    'Permission "%s" sets requiresAppSeat=true on non-app slot "%s".',
                    $key,
                    $tariffSlot,
                ),
            );
        }

        $riskClass = is_string($meta['risk_class'] ?? null)
            ? $meta['risk_class']
            : ($definition->sensitive ? CompiledPermissionEntry::RISK_ELEVATED : CompiledPermissionEntry::RISK_STANDARD);

        if (!in_array($riskClass, CompiledPermissionEntry::VALID_RISK_CLASSES, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'access.catalog_invalid_permission_key',
                detail: sprintf('Permission "%s" has invalid riskClass "%s".', $key, $riskClass),
            );
        }

        $legacyAliases = [];
        if (is_array($meta['legacy_aliases'] ?? null)) {
            foreach ($meta['legacy_aliases'] as $alias) {
                $parts = is_string($alias) ? explode('.', $alias) : [];
                if (!is_string($alias) || preg_match('/\A[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*){2,3}\z/', $alias) !== 1
                    || (!in_array($parts[0], $ownership['domains'], true)
                    && !in_array($parts[0], $ownership['legacy_domains'] ?? [], true))) {
                    throw new DomainProblem(ProblemCategory::Authorization, 'access.catalog_domain_ownership_violation',
                        sprintf('Contributor "%s" cannot declare an unowned permission alias on "%s".', $contributorClass, $key));
                }
                $legacyAliases[] = $alias;
            }
        }
        sort($legacyAliases, SORT_STRING);

        /** @var array<string, mixed> $flsFields */
        $flsFields = is_array($meta['fls_fields'] ?? null) ? $meta['fls_fields'] : [];

        return new CompiledPermissionEntry(
            key: $key,
            domain: $domain,
            title: $definition->title,
            description: $definition->description,
            supportedScopes: $definition->supportedScopes,
            tariffSlot: $tariffSlot,
            requiresAppSeat: $requiresAppSeat,
            riskClass: $riskClass,
            grantableToCustomRoles: $grantable,
            isSystemCapability: (bool) ($meta['is_system_capability'] ?? false),
            legacyAliases: array_values(array_unique($legacyAliases)),
            flsFields: $flsFields,
            ownerModule: $ownership['module'],
            sensitive: $definition->sensitive,
        );
    }

    /**
     * @param list<array{contributor: PermissionCatalogContributor, module: string, grants: list<RolePresetGrant>, presetMeta: array<string, array<string, mixed>>}> $collectedPresets
     * @param array<string, CompiledPermissionEntry> $entries
     * @return array<string, array{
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
     * }>
     */
    private function compilePresets(array $collectedPresets, array $entries): array
    {
        /** @var array<string, array{preset_key: string, role_code: string, name: string, target_archetype: ?string, required_app_slot: ?string, requires_app_seat: bool, scope_ceiling: string, hierarchy_rank: int, assign_by_default: bool, permission_keys: list<string>, grants: array<string, array{data_scope: string, field_policy: array<string, mixed>}>}> $presets */
        $presets = [];

        foreach (CompiledPermissionCatalog::ARCHETYPE_METADATA as $archetypeKey => $meta) {
            $presets[$archetypeKey] = [
                'preset_key' => $archetypeKey,
                'role_code' => $meta['role_code'],
                'name' => $meta['name'],
                'target_archetype' => $archetypeKey,
                'required_app_slot' => null,
                'requires_app_seat' => false,
                'scope_ceiling' => $meta['scope_ceiling'],
                'hierarchy_rank' => $meta['hierarchy_rank'],
                'assign_by_default' => $archetypeKey === CompiledPermissionCatalog::ARCHETYPE_EMPLOYEE,
                'permission_keys' => [],
                'grants' => [],
            ];
        }

        foreach ($collectedPresets as $bundle) {
            foreach ($bundle['grants'] as $grant) {
                $slug = $grant->presetSlug;
                $meta = is_array($bundle['presetMeta'][$slug] ?? null) ? $bundle['presetMeta'][$slug] : [];
                $targetArchetype = is_string($meta['target_archetype'] ?? null)
                    ? $meta['target_archetype']
                    : (CompiledPermissionCatalog::SLUG_TO_ARCHETYPE[$slug] ?? null);

                $presetKey = $targetArchetype ?? (is_string($meta['preset_key'] ?? null) ? $meta['preset_key'] : $slug);
                $tariffSlot = is_string($meta['tariff_slot'] ?? null) ? $meta['tariff_slot'] : 'plan:base';
                $requiresSeat = (bool) ($meta['requires_app_seat'] ?? ($targetArchetype === null && str_starts_with($tariffSlot, 'app:')));

                if ($targetArchetype !== null && !isset($presets[$targetArchetype])) {
                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'access.catalog_invalid_archetype',
                        detail: sprintf('Unknown SystemRoleArchetype "%s" in preset "%s".', $targetArchetype, $slug),
                    );
                }

                if (!isset($presets[$presetKey])) {
                    $presets[$presetKey] = [
                        'preset_key' => $presetKey,
                        'role_code' => str_replace('.', '_', $presetKey),
                        'name' => is_string($meta['name'] ?? null) ? $meta['name'] : ucwords(str_replace(['.', '_'], ' ', $presetKey)),
                        'target_archetype' => null,
                        'required_app_slot' => $tariffSlot !== 'plan:base' ? $tariffSlot : null,
                        'requires_app_seat' => $requiresSeat,
                        'scope_ceiling' => is_string($meta['scope_ceiling'] ?? null) ? $meta['scope_ceiling'] : 'company',
                        'hierarchy_rank' => (int) ($meta['hierarchy_rank'] ?? 60),
                        'assign_by_default' => $grant->assignByDefault,
                        'permission_keys' => [],
                        'grants' => [],
                    ];
                } elseif ($grant->assignByDefault) {
                    $presets[$presetKey]['assign_by_default'] = true;
                }

                $grantOverrides = is_array($meta['grants'] ?? null) ? $meta['grants'] : [];
                foreach ($grant->permissionKeys as $permKey) {
                    if (!isset($entries[$permKey])) {
                        throw new DomainProblem(
                            category: ProblemCategory::Validation,
                            errorCode: 'access.catalog_unknown_preset_permission',
                            detail: sprintf('Preset "%s" references undeclared permission "%s".', $presetKey, $permKey),
                        );
                    }
                    if (!$entries[$permKey]->grantableToCustomRoles) {
                        throw new DomainProblem(
                            category: ProblemCategory::Validation,
                            errorCode: 'access.catalog_infra_permission_not_grantable',
                            detail: sprintf('Non-grantable permission "%s" cannot be placed in preset "%s".', $permKey, $presetKey),
                        );
                    }

                    if (!in_array($permKey, $presets[$presetKey]['permission_keys'], true)) {
                        $presets[$presetKey]['permission_keys'][] = $permKey;
                    }

                    $override = is_array($grantOverrides[$permKey] ?? null) ? $grantOverrides[$permKey] : [];
                    $dataScope = is_string($override['data_scope'] ?? null)
                        ? $override['data_scope']
                        : $this->defaultDataScopeForPreset($presets[$presetKey]['scope_ceiling'], $entries[$permKey]);
                    $this->assertScopeWithinCeiling($presetKey, $permKey, $dataScope, $presets[$presetKey]['scope_ceiling']);
                    $presets[$presetKey]['grants'][$permKey] = [
                        'data_scope' => $dataScope,
                        'field_policy' => is_array($override['field_policy'] ?? null) ? $override['field_policy'] : [],
                    ];
                }
            }
        }

        ksort($presets, SORT_STRING);
        $finalized = [];
        foreach ($presets as $key => $preset) {
            $keys = $preset['permission_keys'];
            sort($keys, SORT_STRING);
            $grants = $preset['grants'];
            ksort($grants, SORT_STRING);

            $hashSubject = [
                'preset_key' => $preset['preset_key'],
                'role_code' => $preset['role_code'],
                'target_archetype' => $preset['target_archetype'],
                'required_app_slot' => $preset['required_app_slot'],
                'requires_app_seat' => $preset['requires_app_seat'],
                'scope_ceiling' => $preset['scope_ceiling'],
                'permission_keys' => $keys,
                'grants' => $grants,
            ];

            $presetHash = hash('sha256', $this->canonicalizer->canonicalizeValue($hashSubject, zeroFloat: true));

            $finalized[$key] = $preset + [
                'permission_keys' => $keys,
                'grants' => $grants,
                'preset_hash' => $presetHash,
            ];
            // A legacy seat proof is valid only on the dedicated CRM seat operations.
            $seatSlug = array_search($key, MemberAuthority::LEGACY_SEAT_PRESETS, true);
            if ($seatSlug !== false) {
                $finalized[$key]['seat_role_slug'] = $seatSlug;
            }
            $finalized[$key]['permission_keys'] = $keys;
            $finalized[$key]['grants'] = $grants;
        }

        return $finalized;
    }

    private function defaultDataScopeForPreset(string $ceiling, CompiledPermissionEntry $entry): string
    {
        if ($entry->supportedScopes === ['own']) {
            return 'own';
        }
        if ($entry->supportedScopes === ['resource']) {
            return 'own';
        }

        return match ($ceiling) {
            'holding_all' => 'holding_all',
            'company' => 'company',
            'department_tree' => (in_array('department_subtree', $entry->supportedScopes, true) || in_array('department_tree', $entry->supportedScopes, true))
                ? 'department_tree'
                : (in_array('department', $entry->supportedScopes, true) ? 'department' : 'own'),
            'coassignee' => 'coassignee',
            default => 'own',
        };
    }

    private function assertScopeWithinCeiling(
        string $presetKey,
        string $permissionKey,
        string $dataScope,
        string $scopeCeiling,
    ): void {
        $ceilingEnum = DataScope::tryFrom($scopeCeiling);
        if ($ceilingEnum === null) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'access.catalog_invalid_scope_ceiling',
                detail: sprintf('Preset "%s" declares invalid scope_ceiling "%s".', $presetKey, $scopeCeiling),
            );
        }

        $grantEnum = DataScope::tryFrom($dataScope);
        if ($grantEnum === null || $grantEnum->rank() > $ceilingEnum->rank()) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'access.catalog_scope_exceeds_ceiling',
                detail: sprintf(
                    'Preset "%s" grant "%s" data_scope "%s" exceeds scope_ceiling "%s".',
                    $presetKey,
                    $permissionKey,
                    $dataScope,
                    $scopeCeiling,
                ),
            );
        }
    }

    /**
     * @param array<string, mixed> $rawMap
     * @return array{by_class: array<string, array{module: string, domains: list<string>, legacy_domains?: list<string>, is_core_crm: bool}>, by_module: array<string, array{module: string, domains: list<string>, legacy_domains?: list<string>, is_core_crm: bool}>, by_domain: array<string, array{module: string, is_core_crm: bool}>}
     */
    private function normalizeOwnershipMap(array $rawMap): array
    {
        $byClass = [];
        $byModule = [];
        $byDomain = [];

        foreach ($rawMap as $key => $value) {
            if (is_string($value)) {
                $byDomain[$key] = ['module' => $value, 'is_core_crm' => false];
                $byModule[$value]['module'] = $value;
                $byModule[$value]['domains'][] = $key;
                $byModule[$value]['is_core_crm'] ??= false;
                continue;
            }

            if (!is_array($value)) {
                continue;
            }

            if (array_is_list($value)) {
                $domains = array_values(array_map(strval(...), $value));
                $entry = ['module' => $key, 'domains' => $domains, 'is_core_crm' => false];
                if (str_contains($key, '\\')) {
                    $byClass[$key] = $entry;
                } else {
                    $byModule[$key] = $entry;
                }
                foreach ($domains as $d) {
                    $byDomain[$d] = ['module' => $key, 'is_core_crm' => false];
                }
                continue;
            }

            $module = is_string($value['module'] ?? null) ? $value['module'] : (is_string($value['owner'] ?? null) ? $value['owner'] : $key);
            $isCoreCrm = (bool) ($value['is_core_crm'] ?? (($value['cell'] ?? '') === 'crm' && ($value['kind'] ?? '') === 'core'));
            $domains = is_array($value['domains'] ?? null)
                ? array_values(array_map(strval(...), $value['domains']))
                : [$key];

            $entry = ['module' => $module, 'domains' => $domains, 'legacy_domains' => $value['legacy_domains'] ?? [], 'is_core_crm' => $isCoreCrm];
            if (is_string($value['class'] ?? null)) {
                $byClass[$value['class']] = $entry;
            }
            if (str_contains($key, '\\')) {
                $byClass[$key] = $entry;
            } elseif (isset($value['domains'])) {
                $byModule[$module] = $entry;
            } else {
                $byDomain[$key] = ['module' => $module, 'is_core_crm' => $isCoreCrm];
            }
        }

        return [
            'by_class' => $byClass,
            'by_module' => $byModule,
            'by_domain' => $byDomain,
        ];
    }

    /**
     * @param array{by_class: array<string, array{module: string, domains: list<string>, legacy_domains?: list<string>, is_core_crm: bool}>, by_module: array<string, array{module: string, domains: list<string>, legacy_domains?: list<string>, is_core_crm: bool}>, by_domain: array<string, array{module: string, is_core_crm: bool}>} $index
     * @return array{module: string, domains: list<string>, legacy_domains?: list<string>, is_core_crm: bool}
     */
    private function resolveOwnershipForContributor(string $contributorClass, array $index): array
    {
        if (isset($index['by_class'][$contributorClass])) {
            return $index['by_class'][$contributorClass];
        }

        // Match by module namespace segment (FlexCrm\Modules\<Module>\... or FlexCrm\Verticals\<Vertical>\...)
        $parts = explode('\\', ltrim($contributorClass, '\\'));
        if (count($parts) >= 3 && $parts[0] === 'FlexCrm' && in_array($parts[1], ['Modules', 'Verticals'], true)) {
            $moduleName = $parts[2];
            if (isset($index['by_module'][$moduleName])) {
                return $index['by_module'][$moduleName];
            }
        }

        $short = (new ReflectionClass($contributorClass))->getShortName();
        if (isset($index['by_module'][$short])) {
            return $index['by_module'][$short];
        }

        throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'access.catalog_domain_ownership_violation',
            detail: sprintf('Contributor "%s" has no ownership entry in moduleDomainOwnershipMap (S15).', $contributorClass),
        );
    }
}
