<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Domain\Services;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\EntityDirectory\Domain\Contracts\EntityAccessAdapter;
use FlexCrm\Modules\EntityDirectory\Domain\Contracts\EntityAccessAdapterRegistry;
use FlexCrm\Modules\EntityDirectory\Domain\Contracts\EntityTypeCatalogRepository;
use FlexCrm\Modules\EntityDirectory\Domain\Entities\RegisteredEntityType;
use FlexCrm\Sdk\Entity\EntityTypeContributor;
use FlexCrm\Sdk\Entity\EntityTypeDescriptor;
use FlexCrm\Sdk\Entity\EntityTypeKey;
use InvalidArgumentException;

/**
 * Two-tier EntityTypeRegistry (ADR-N11).
 *
 * Tier 1 (AOT): descriptors of `EntityTypeContributor`s compiled from every ModuleManifest (`sales.deal`,
 * `tasks.task`, `projects.project`, `vert_*.*`, ...). Tier 2 (runtime): `sp.<slug>` smart-process rows of
 * `entities.entity_type_catalog` (0 DDL). Duplicate keys, invalid keys and AOT use of the reserved `sp` domain are
 * rejected. The registry also maps every type to its owning-module EntityAccessAdapter.
 */
final class EntityTypeRegistry implements EntityAccessAdapterRegistry
{
    /** @var array<string, RegisteredEntityType>|null */
    private ?array $aot = null;

    /** @var array<string, EntityAccessAdapter>|null */
    private ?array $adapterIndex = null;

    /**
     * @param iterable<EntityTypeContributor> $contributors
     * @param iterable<EntityAccessAdapter> $adapters
     */
    public function __construct(
        private readonly iterable $contributors,
        private readonly EntityTypeCatalogRepository $catalog,
        private readonly iterable $adapters = [],
    ) {}

    /**
     * Validated AOT tier keyed by type key (built once, deterministic order).
     *
     * @return array<string, RegisteredEntityType>
     */
    #[\NoDiscard]
    public function aotTypes(): array
    {
        if ($this->aot !== null) {
            return $this->aot;
        }

        $types = [];
        foreach ($this->contributors as $contributor) {
            foreach ($contributor->entityTypes() as $descriptor) {
                if (! $descriptor instanceof EntityTypeDescriptor) {
                    throw self::problem('entities.invalid_entity_type', sprintf(
                        'Contributor %s returned a non-EntityTypeDescriptor entry.',
                        $contributor::class,
                    ));
                }
                $key = $descriptor->typeKey->value;
                if (isset($types[$key])) {
                    throw self::problem('entities.duplicate_entity_type', sprintf(
                        'Entity type "%s" is contributed more than once.',
                        $key,
                    ), ProblemCategory::Conflict);
                }
                $types[$key] = RegisteredEntityType::fromDescriptor($descriptor, self::moduleOf($contributor));
            }
        }
        ksort($types, SORT_STRING);

        return $this->aot = $types;
    }

    /**
     * Merged AOT + active runtime types visible to the company. A runtime row colliding with an AOT key is rejected.
     *
     * @return array<string, RegisteredEntityType>
     */
    #[\NoDiscard]
    public function typesFor(?string $companyId): array
    {
        $types = $this->aotTypes();
        foreach ($this->catalog->listActive($companyId) as $record) {
            $runtime = RegisteredEntityType::fromCatalogRecord($record);
            $key = $runtime->typeKey->value;
            if (isset($types[$key])) {
                throw self::problem('entities.duplicate_entity_type', sprintf(
                    'Catalog entity type "%s" collides with an already registered type.',
                    $key,
                ), ProblemCategory::Conflict);
            }
            if ($runtime->isVisibleTo($companyId)) {
                $types[$key] = $runtime;
            }
        }
        ksort($types, SORT_STRING);

        return $types;
    }

    /**
     * Resolves one type for the company; null for unknown, inactive or foreign-company types.
     */
    #[\NoDiscard]
    public function find(string $typeKey, ?string $companyId): ?RegisteredEntityType
    {
        $aot = $this->aotTypes();
        if (isset($aot[$typeKey])) {
            return $aot[$typeKey];
        }
        if (preg_match(RegisteredEntityType::RUNTIME_KEY_PATTERN, $typeKey) !== 1) {
            return null;
        }
        $record = $this->catalog->find($typeKey);
        if ($record === null) {
            return null;
        }
        $runtime = RegisteredEntityType::fromCatalogRecord($record);

        return $runtime->isVisibleTo($companyId) ? $runtime : null;
    }

    /**
     * Types among `$typeKeys` that are visible to the company.
     *
     * AOT keys resolve from memory. Runtime keys share one catalog read with the same company predicate as
     * {@see EntityTypeCatalogRepository::listActive()}; the result is not cached on this registry.
     *
     * @param list<string> $typeKeys
     * @return array<string, RegisteredEntityType>
     */
    #[\NoDiscard]
    public function findVisible(array $typeKeys, ?string $companyId): array
    {
        $wanted = [];
        foreach ($typeKeys as $typeKey) {
            if (! is_string($typeKey) || $typeKey === '' || isset($wanted[$typeKey])) {
                continue;
            }
            $wanted[$typeKey] = true;
        }
        if ($wanted === []) {
            return [];
        }

        $resolved = [];
        $runtimeKeys = [];
        $aot = $this->aotTypes();
        foreach (array_keys($wanted) as $typeKey) {
            if (isset($aot[$typeKey])) {
                if ($aot[$typeKey]->isVisibleTo($companyId)) {
                    $resolved[$typeKey] = $aot[$typeKey];
                }
                continue;
            }
            if (preg_match(RegisteredEntityType::RUNTIME_KEY_PATTERN, $typeKey) === 1) {
                $runtimeKeys[] = $typeKey;
            }
        }
        if ($runtimeKeys === []) {
            return $resolved;
        }

        foreach ($this->catalog->findActiveForCompany($runtimeKeys, $companyId) as $record) {
            $runtime = RegisteredEntityType::fromCatalogRecord($record);
            $key = $runtime->typeKey->value;
            if (isset($wanted[$key]) && ! isset($aot[$key]) && $runtime->isVisibleTo($companyId)) {
                $resolved[$key] = $runtime;
            }
        }

        return $resolved;
    }

    /**
     * Validates that a runtime `sp.<slug>` key is well-formed and not yet taken by any tier.
     */
    #[\NoDiscard]
    public function assertRuntimeKeyAvailable(string $typeKey): EntityTypeKey
    {
        if (preg_match(RegisteredEntityType::RUNTIME_KEY_PATTERN, $typeKey) !== 1) {
            throw self::problem('entities.invalid_entity_type', sprintf(
                'Runtime entity type "%s" must match sp.<slug> (lowercase snake_case, 2..40 chars).',
                $typeKey,
            ));
        }
        try {
            $key = EntityTypeKey::fromString($typeKey);
        } catch (InvalidArgumentException $error) {
            throw self::problem('entities.invalid_entity_type', $error->getMessage());
        }
        if (isset($this->aotTypes()[$typeKey]) || $this->catalog->find($typeKey) !== null) {
            throw self::problem('entities.duplicate_entity_type', sprintf(
                'Entity type "%s" is already registered.',
                $typeKey,
            ), ProblemCategory::Conflict);
        }

        return $key;
    }

    public function adapterFor(EntityTypeKey $type): ?EntityAccessAdapter
    {
        $index = $this->adapterIndex();

        return $index[$type->value] ?? $index[$type->domain().'.*'] ?? null;
    }

    /**
     * @return array<string, EntityAccessAdapter>
     */
    private function adapterIndex(): array
    {
        if ($this->adapterIndex !== null) {
            return $this->adapterIndex;
        }
        $index = [];
        foreach ($this->adapters as $adapter) {
            foreach ($adapter->supportedTypes() as $pattern) {
                if (preg_match('/^[a-z][a-z0-9_]{1,31}\.(?:\*|[a-z][a-z0-9_]{1,47})$/D', $pattern) !== 1) {
                    throw self::problem('entities.invalid_access_adapter', sprintf(
                        'Adapter %s declares an invalid type pattern "%s".',
                        $adapter::class,
                        $pattern,
                    ), ProblemCategory::Internal);
                }
                if (isset($index[$pattern])) {
                    throw self::problem('entities.duplicate_access_adapter', sprintf(
                        'Entity type pattern "%s" has more than one access adapter.',
                        $pattern,
                    ), ProblemCategory::Internal);
                }
                $index[$pattern] = $adapter;
            }
        }

        return $this->adapterIndex = $index;
    }

    private static function moduleOf(EntityTypeContributor $contributor): string
    {
        if (preg_match('/^FlexCrm\\\\(?:Modules|Verticals)\\\\([A-Za-z0-9]+)\\\\/', $contributor::class, $m) === 1) {
            return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $m[1]));
        }

        return 'core';
    }

    private static function problem(string $code, string $detail, ProblemCategory $category = ProblemCategory::Validation): DomainProblem
    {
        return new DomainProblem(category: $category, errorCode: $code, detail: $detail);
    }
}
