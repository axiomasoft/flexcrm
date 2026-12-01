<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Settings;

enum SettingsScopeLevel: int
{
    case SystemDefault = 0;
    case PlanOrAppDefault = 1;
    case Account = 2;
    case Company = 3;
    case Department = 4;
    case ActiveRole = 5;
    case User = 6;
}

final readonly class SettingDefinition
{
    /**
     * @param string $key `<domain>.<group>.<setting>` (e.g. `sales.pipeline.lead_mode`, `notifications.quiet_hours.enabled`)
     * @param array<string, mixed> $jsonSchema JSON Schema Draft 2020-12 (`0` float for monetary/exact quantities!)
     * @param list<SettingsScopeLevel> $allowedOverrideLevels
     */
    public function __construct(
        public string $key,
        public array $jsonSchema,
        public mixed $defaultValue,
        public array $allowedOverrideLevels,
        public string $readPermission,
        public string $writePermission,
        public bool $isSecret = false, // Encrypted with XChaCha20-Poly1305 PAE, never returned in DTO/MCP/logs
        public bool $requiresHitlForAgent = true,
    ) {}
}

/**
 * Cross-cell declarative settings contributor compiled into OPcache and served `< 1ms`
 * across all 6 cells from Redis `{cfg:<accountId>}` sparse override snapshot.
 */
interface ModuleSettingsContributor
{
    public function moduleId(): string;

    /**
     * @return list<SettingDefinition>
     */
    public function settings(): array;
}
