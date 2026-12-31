<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Domain\Entities;

use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCMS\Kernel\Problem\ProblemCategory;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Entity\EntityTypeDescriptor;
use FlexCMS\Sdk\Entity\EntityTypeKey;
use InvalidArgumentException;

/**
 * One entry of the two-tier EntityTypeRegistry (ADR-N11): an AOT descriptor contributed at build time
 * (`aot_core` / `aot_vertical`) or a runtime smart-process catalog row (`runtime_sp`, `sp.<slug>`, 0 DDL).
 */
final readonly class RegisteredEntityType
{
    public const string SOURCE_AOT_CORE = 'aot_core';

    public const string SOURCE_AOT_VERTICAL = 'aot_vertical';

    public const string SOURCE_RUNTIME_SP = 'runtime_sp';

    public const array SOURCE_KINDS = [self::SOURCE_AOT_CORE, self::SOURCE_AOT_VERTICAL, self::SOURCE_RUNTIME_SP];

    /** Runtime keys are restricted to the reserved smart-process domain (`entities.entity_type_catalog` CHECK). */
    public const string RUNTIME_KEY_PATTERN = '/^sp\.[a-z][a-z0-9_]{1,39}$/D';

    private const string VERTICAL_DOMAIN_PATTERN = '/^vert(?:_[a-z0-9_]+)?$/D';

    public const array CANONICAL_CELLS = ['central', 'crm', 'files', 'messenger', 'feed', 'ai'];

    private const string MODULE_PATTERN = '/^[a-z][a-z0-9_]{1,63}$/D';

    public function __construct(
        public EntityTypeKey $typeKey,
        public string $sourceKind,
        public string $capabilityPrefix,
        public ?string $companyId,
        public string $ownerCell,
        public string $ownerModule,
        public string $displayName,
        public string $displayNamePlural,
        public ?string $requiredAppSlot = null,
        public bool $requiresAppSeat = false,
        public bool $isActive = true,
        public int $schemaVersion = 1,
        public bool $discussionEnabled = false,
        public bool $readOnlyOnMerge = true,
    ) {
        if (! in_array($sourceKind, self::SOURCE_KINDS, true)) {
            throw self::invalid(sprintf('Unknown entity type source kind "%s".', $sourceKind));
        }
        $isRuntimeKey = preg_match(self::RUNTIME_KEY_PATTERN, $typeKey->value) === 1;
        if ($sourceKind === self::SOURCE_RUNTIME_SP && ! $isRuntimeKey) {
            throw self::invalid(sprintf('Runtime entity type "%s" must match sp.<slug> (2..40 chars).', $typeKey->value));
        }
        if ($sourceKind !== self::SOURCE_RUNTIME_SP && $typeKey->isSmartProcess()) {
            throw self::invalid(sprintf('AOT entity type "%s" must not use the reserved runtime "sp" domain.', $typeKey->value));
        }
        if ($sourceKind === self::SOURCE_RUNTIME_SP && $companyId === null) {
            throw self::invalid(sprintf('Runtime entity type "%s" must be owned by a company.', $typeKey->value));
        }
        if (preg_match(EntityTypeKey::PATTERN, $capabilityPrefix) !== 1) {
            throw self::invalid(sprintf('Capability prefix "%s" must match <domain>.<entity>.', $capabilityPrefix));
        }
        if (! in_array($ownerCell, self::CANONICAL_CELLS, true)) {
            throw self::invalid(sprintf('Owner cell "%s" is not a canonical cell.', $ownerCell));
        }
        if (preg_match(self::MODULE_PATTERN, $ownerModule) !== 1) {
            throw self::invalid(sprintf('Owner module "%s" must be lowercase snake_case.', $ownerModule));
        }
        if (trim($displayName) === '' || trim($displayNamePlural) === '') {
            throw self::invalid(sprintf('Entity type "%s" requires singular and plural titles.', $typeKey->value));
        }
        if ($requiredAppSlot !== null && preg_match(RequiresEntitlement::APP_SLOT_PATTERN, $requiredAppSlot) !== 1) {
            throw self::invalid(sprintf('Entity type "%s" app slot "%s" must match (plan|app|addon|pack):<slug>.', $typeKey->value, $requiredAppSlot));
        }
        if ($requiresAppSeat && $requiredAppSlot === null) {
            throw self::invalid(sprintf('Entity type "%s" requires an app seat but declares no tariff slot.', $typeKey->value));
        }
        if ($schemaVersion < 1) {
            throw self::invalid('Entity type schema version must be >= 1.');
        }
    }

    #[\NoDiscard]
    public static function fromDescriptor(EntityTypeDescriptor $descriptor, string $ownerModule = 'core'): self
    {
        $kind = preg_match(self::VERTICAL_DOMAIN_PATTERN, $descriptor->typeKey->domain()) === 1
            ? self::SOURCE_AOT_VERTICAL
            : self::SOURCE_AOT_CORE;

        $discussionProfile = $descriptor->extensions['discussionProfile'] ?? null;
        $discussionEnabled = is_object($discussionProfile) && property_exists($discussionProfile, 'enabled')
            ? (bool) $discussionProfile->enabled
            : false;
        $readOnlyOnMerge = is_object($discussionProfile) && property_exists($discussionProfile, 'readOnlyOnMerge')
            ? (bool) $discussionProfile->readOnlyOnMerge
            : true;

        return new self(
            typeKey: $descriptor->typeKey,
            sourceKind: $kind,
            capabilityPrefix: $descriptor->typeKey->value,
            companyId: null,
            ownerCell: $descriptor->ownerApp,
            ownerModule: $ownerModule,
            displayName: $descriptor->displayName,
            displayNamePlural: $descriptor->displayName,
            requiredAppSlot: $descriptor->requiredAppSlot,
            requiresAppSeat: false,
            isActive: true,
            schemaVersion: 1,
            discussionEnabled: $discussionEnabled,
            readOnlyOnMerge: $readOnlyOnMerge,
        );
    }

    /**
     * @param array{
     *     type_key: string,
     *     source_kind: string,
     *     capability_prefix: string,
     *     company_id: ?string,
     *     is_active: bool,
     *     schema_version: int,
     *     owner_cell: string,
     *     owner_module: string,
     *     title_singular: string,
     *     title_plural: string,
     *     tariff_slot: ?string,
     *     requires_app_seat: bool,
     *     capabilities: array<string, mixed>,
     *     created_by_actor_id: ?string
     * } $record
     */
    #[\NoDiscard]
    public static function fromCatalogRecord(array $record): self
    {
        try {
            $key = EntityTypeKey::fromString($record['type_key']);
        } catch (InvalidArgumentException $error) {
            throw self::invalid($error->getMessage());
        }
        $capabilities = $record['capabilities'];

        return new self(
            typeKey: $key,
            sourceKind: $record['source_kind'],
            capabilityPrefix: $record['capability_prefix'],
            companyId: $record['company_id'],
            ownerCell: $record['owner_cell'],
            ownerModule: $record['owner_module'],
            displayName: $record['title_singular'],
            displayNamePlural: $record['title_plural'],
            requiredAppSlot: $record['tariff_slot'],
            requiresAppSeat: $record['requires_app_seat'],
            isActive: $record['is_active'],
            schemaVersion: $record['schema_version'],
            discussionEnabled: ($capabilities['discussion'] ?? false) === true,
            readOnlyOnMerge: ($capabilities['read_only_on_merge'] ?? true) !== false,
        );
    }

    #[\NoDiscard]
    public function isRuntime(): bool
    {
        return $this->sourceKind === self::SOURCE_RUNTIME_SP;
    }

    /**
     * AOT and account-wide rows are visible everywhere; runtime rows only inside their owning company.
     */
    #[\NoDiscard]
    public function isVisibleTo(?string $companyId): bool
    {
        return $this->isActive && ($this->companyId === null || $this->companyId === $companyId);
    }

    /**
     * True when the type is gated by a paid app slot that the signed context does not license.
     *
     * @param list<string> $licensedAppSlots
     */
    #[\NoDiscard]
    public function lacksLicensedSlot(array $licensedAppSlots): bool
    {
        return $this->requiredAppSlot !== null && ! in_array($this->requiredAppSlot, $licensedAppSlots, true);
    }

    /**
     * @return array{
     *     type_key: string,
     *     source_kind: string,
     *     capability_prefix: string,
     *     company_id: ?string,
     *     is_active: bool,
     *     schema_version: int,
     *     owner_cell: string,
     *     owner_module: string,
     *     title_singular: string,
     *     title_plural: string,
     *     tariff_slot: ?string,
     *     requires_app_seat: bool,
     *     capabilities: array<string, mixed>,
     *     created_by_actor_id: ?string
     * }
     */
    #[\NoDiscard]
    public function toCatalogRecord(?string $createdByActorId): array
    {
        return [
            'type_key' => $this->typeKey->value,
            'source_kind' => $this->sourceKind,
            'capability_prefix' => $this->capabilityPrefix,
            'company_id' => $this->companyId,
            'is_active' => $this->isActive,
            'schema_version' => $this->schemaVersion,
            'owner_cell' => $this->ownerCell,
            'owner_module' => $this->ownerModule,
            'title_singular' => $this->displayName,
            'title_plural' => $this->displayNamePlural,
            'tariff_slot' => $this->requiredAppSlot,
            'requires_app_seat' => $this->requiresAppSeat,
            'capabilities' => [
                'discussion' => $this->discussionEnabled,
                'read_only_on_merge' => $this->readOnlyOnMerge,
            ],
            'created_by_actor_id' => $createdByActorId,
        ];
    }

    private static function invalid(string $detail): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'entities.invalid_entity_type',
            detail: $detail,
        );
    }
}
