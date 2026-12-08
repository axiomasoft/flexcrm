<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Domain;

use FlexCrm\Modules\VerticalHost\Contracts\VerticalDescriptor;
use FlexCrm\Modules\VerticalHost\Contracts\VerticalModule;
use InvalidArgumentException;
use Opis\JsonSchema\Validator;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;

final readonly class VerticalManifestValidator
{
    public function __construct(private string $schema) {}

    public function validate(array $manifest): VerticalDescriptor
    {
        $json = json_encode((object) $manifest, JSON_THROW_ON_ERROR);
        if (!(new Validator())->validate(json_decode($json, false, flags: JSON_THROW_ON_ERROR), $this->schema)->isValid()) {
            throw new InvalidArgumentException('Invalid vertical manifest.');
        }

        $slug = $manifest['slug'];
        $kebab = str_replace('_', '-', $slug);
        $prefix = '/api/v1/apps/'.$kebab;
        $contract = $manifest['contract_class'];
        $plugin = $manifest['extension_plugin_class'];
        if ($manifest['schema_name'] !== 'vert_'.$slug
            || $manifest['schema_set_name'] !== 'vert-'.$kebab
            || $manifest['tariff_slot'] !== 'app:'.$slug
            || ($manifest['rest_prefix'] ?? $prefix) !== $prefix
            || ($manifest['owner_cell'] ?? 'crm-core') !== 'crm-core'
            || !is_a($contract, VerticalModule::class, true)
            || is_a($contract, ExtensionPlugin::class, true)
            || !is_a($plugin, ExtensionPlugin::class, true)
            || is_a($plugin, VerticalModule::class, true)) {
            throw new InvalidArgumentException('Invalid vertical composition or slug-derived metadata.');
        }

        foreach (['feature_flags', 'quota_metrics'] as $key) {
            foreach ($manifest[$key] ?? [] as $value) {
                if (!str_starts_with($value, $slug.'.') && !str_starts_with($value, 'vert.'.$slug.'.')) {
                    throw new InvalidArgumentException('Vertical feature or quota namespace is invalid.');
                }
            }
        }
        $legacyToolPrefix = str_replace('_', '', $slug).'.';
        foreach ($manifest['mcp_tools'] as $tool) {
            if (!str_starts_with($tool, $slug.'_') && !str_starts_with($tool, $legacyToolPrefix)) {
                throw new InvalidArgumentException('Vertical MCP tool namespace is invalid.');
            }
        }

        return new VerticalDescriptor($slug, $manifest['version'], $manifest['display_name'] ?? $slug,
            $manifest['schema_name'], $manifest['schema_set_name'], $manifest['tariff_slot'], $prefix, $contract);
    }
}
