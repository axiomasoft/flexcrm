<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Infrastructure\Panels;

use FlexCMS\Panels\Registries\SettingsSchemaRegistry;
use FlexCMS\Sdk\Settings\CrmSettingsHierarchy;
use FlexCMS\Sdk\Settings\ModuleSettingsContributor;
use FlexCMS\Sdk\Settings\SettingDefinition;
use FlexCMS\Sdk\Settings\SettingsScopeHierarchy;

/**
 * Bridges FlexCRM declarative `ModuleSettingsContributor` / `SettingDefinition` objects
 * and the canonical 7-level `CrmSettingsHierarchy` (`global` root) into `FlexCMS\Panels\Registries\SettingsSchemaRegistry`.
 */
final readonly class CrmSettingsSchemaRegistrar
{
    public function __construct(
        private SettingsScopeHierarchy $hierarchy = new CrmSettingsHierarchy(),
    ) {}

    public function hierarchy(): SettingsScopeHierarchy
    {
        return $this->hierarchy;
    }

    /**
     * @param iterable<ModuleSettingsContributor> $contributors
     */
    public function registerContributors(
        SettingsSchemaRegistry $registry,
        iterable $contributors,
    ): SettingsSchemaRegistry {
        $definitions = [];
        foreach ($contributors as $contributor) {
            foreach ($contributor->settings() as $definition) {
                $definitions[] = $definition;
            }
        }

        return $this->registerDefinitions($registry, $definitions);
    }

    /**
     * @param iterable<SettingDefinition> $definitions
     */
    public function registerDefinitions(
        SettingsSchemaRegistry $registry,
        iterable $definitions,
    ): SettingsSchemaRegistry {
        /** @var array<string, array<string, array<string, mixed>>> $grouped */
        $grouped = [];
        $levels = $this->hierarchy->levels();

        foreach ($definitions as $definition) {
            [$namespace, $settingKey] = self::splitKey($definition->key);
            $minIdx = max(0, $definition->minEditableLevel->value - 1);
            $maxIdx = min(count($levels) - 1, $definition->maxOverrideLevel->value - 1);
            $allowedLevels = $maxIdx >= $minIdx
                ? array_slice($levels, $minIdx, $maxIdx - $minIdx + 1)
                : [$this->hierarchy->defaultLevel()];

            $propertySchema = $definition->jsonSchema202012;
            $propertySchema['default'] = $definition->defaultValue;
            $propertySchema['x-flex-secret'] = $definition->secret;
            $propertySchema['x-flex-public-safe'] = (! $definition->secret && $definition->clientVisible);
            $propertySchema['x-flex-levels'] = $allowedLevels;

            $grouped[$namespace][$settingKey] = $propertySchema;
        }

        ksort($grouped, SORT_STRING);
        foreach ($grouped as $namespace => $properties) {
            ksort($properties, SORT_STRING);
            $registry->registerSchema($namespace, [
                'type' => 'object',
                'properties' => $properties,
            ]);
        }

        return $registry;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private static function splitKey(string $fullKey): array
    {
        $dotPos = strpos($fullKey, '.');
        if ($dotPos === false || $dotPos === 0 || $dotPos === strlen($fullKey) - 1) {
            return ['global', $fullKey];
        }

        return [substr($fullKey, 0, $dotPos), substr($fullKey, $dotPos + 1)];
    }
}
