<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Domain\ValueObjects;

use InvalidArgumentException;

/**
 * Immutable entry in the AOT-compiled permission catalog (`ADR-N17`, `CF-12`).
 */
final readonly class CompiledPermissionEntry
{
    public const string RISK_LOW = 'low';
    public const string RISK_STANDARD = 'standard';
    public const string RISK_ELEVATED = 'elevated';
    public const string RISK_CRITICAL = 'critical';

    /** @var list<string> */
    public const array VALID_RISK_CLASSES = [
        self::RISK_LOW,
        self::RISK_STANDARD,
        self::RISK_ELEVATED,
        self::RISK_CRITICAL,
    ];

    /**
     * @param list<string> $supportedScopes
     * @param list<string> $legacyAliases
     * @param array<string, mixed> $flsFields
     */
    public function __construct(
        public string $key,
        public string $domain,
        public string $title,
        public string $description,
        public array $supportedScopes,
        public string $tariffSlot = 'plan:base',
        public bool $requiresAppSeat = false,
        public string $riskClass = self::RISK_STANDARD,
        public bool $grantableToCustomRoles = true,
        public bool $isSystemCapability = false,
        public array $legacyAliases = [],
        public array $flsFields = [],
        public string $ownerModule = '',
        public bool $sensitive = false,
    ) {
        if (!in_array($riskClass, self::VALID_RISK_CLASSES, true)) {
            throw new InvalidArgumentException(sprintf('Invalid riskClass "%s" for permission "%s".', $riskClass, $key));
        }
    }

    public function isCritical(): bool
    {
        return $this->riskClass === self::RISK_CRITICAL;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'domain' => $this->domain,
            'title' => $this->title,
            'description' => $this->description,
            'supported_scopes' => $this->supportedScopes,
            'tariff_slot' => $this->tariffSlot,
            'requires_app_seat' => $this->requiresAppSeat,
            'risk_class' => $this->riskClass,
            'grantable_to_custom_roles' => $this->grantableToCustomRoles,
            'is_system_capability' => $this->isSystemCapability,
            'legacy_aliases' => $this->legacyAliases,
            'fls_fields' => $this->flsFields,
            'owner_module' => $this->ownerModule,
            'sensitive' => $this->sensitive,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        /** @var list<string> $scopes */
        $scopes = array_values(array_map(strval(...), is_array($data['supported_scopes'] ?? null) ? $data['supported_scopes'] : []));
        /** @var list<string> $aliases */
        $aliases = array_values(array_map(strval(...), is_array($data['legacy_aliases'] ?? null) ? $data['legacy_aliases'] : []));
        /** @var array<string, mixed> $flsFields */
        $flsFields = is_array($data['fls_fields'] ?? null) ? $data['fls_fields'] : [];

        return new self(
            key: (string) ($data['key'] ?? ''),
            domain: (string) ($data['domain'] ?? ''),
            title: (string) ($data['title'] ?? ''),
            description: (string) ($data['description'] ?? ''),
            supportedScopes: $scopes,
            tariffSlot: (string) ($data['tariff_slot'] ?? 'plan:base'),
            requiresAppSeat: (bool) ($data['requires_app_seat'] ?? false),
            riskClass: (string) ($data['risk_class'] ?? self::RISK_STANDARD),
            grantableToCustomRoles: (bool) ($data['grantable_to_custom_roles'] ?? true),
            isSystemCapability: (bool) ($data['is_system_capability'] ?? false),
            legacyAliases: $aliases,
            flsFields: $flsFields,
            ownerModule: (string) ($data['owner_module'] ?? ''),
            sensitive: (bool) ($data['sensitive'] ?? false),
        );
    }
}
