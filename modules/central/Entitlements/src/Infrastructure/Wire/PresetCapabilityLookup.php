<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Wire;

use JsonException;

/**
 * Resolves verified preset capabilities from the AOT-compiled `access-catalog.json`
 * (or `access_catalog.php`) for a signed Wire `active_role_slug` (fail-closed when missing or unrecognized, `S11`).
 */
final readonly class PresetCapabilityLookup
{
    private string $catalogPath;

    public function __construct(?string $catalogPath = null)
    {
        $this->catalogPath = $catalogPath ?? dirname(__DIR__, 6).'/architecture/manifests/access-catalog.json';
    }

    /**
     * @return list<string>|null
     */
    public function forRoleSlug(?string $roleSlug): ?array
    {
        if ($roleSlug === null || $roleSlug === '' || !is_file($this->catalogPath)) {
            return null;
        }

        $decoded = $this->loadCatalog();
        if (!is_array($decoded) || !is_array($decoded['presets'] ?? null)) {
            return null;
        }

        foreach ($decoded['presets'] as $presetKey => $preset) {
            if (!is_array($preset)) {
                continue;
            }
            $aliases = is_array($preset['legacy_role_slugs'] ?? null) ? $preset['legacy_role_slugs'] : [];
            $matches = ($preset['role_code'] ?? null) === $roleSlug
                || ($preset['preset_key'] ?? null) === $roleSlug
                || ($preset['target_archetype'] ?? null) === $roleSlug
                || $presetKey === $roleSlug
                || in_array($roleSlug, $aliases, true);
            if (!$matches || !is_array($preset['permission_keys'] ?? null)) {
                continue;
            }

            $capabilities = [];
            foreach ($preset['permission_keys'] as $key) {
                if (is_string($key) && $key !== '') {
                    $capabilities[] = $key;
                }
            }

            return $capabilities;
        }

        return null;
    }

    /**
     * @return array<mixed>|null
     */
    private function loadCatalog(): ?array
    {
        if (str_ends_with($this->catalogPath, '.php')) {
            $loaded = require $this->catalogPath;

            return is_array($loaded) ? $loaded : null;
        }

        $raw = file_get_contents($this->catalogPath);
        if (!is_string($raw) || $raw === '') {
            return null;
        }

        try {
            $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }
}
