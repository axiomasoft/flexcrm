<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Wire;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use Throwable;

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

    public function allowsSeatManagement(?string $slug, mixed $key): bool
    {
        if ($slug === null || $slug === '' || !is_string($key) || !is_file($this->catalogPath)) {
            return false;
        }
        $presets = $this->loadCatalog()['presets'] ?? [];
        $matches = array_filter($presets, static fn (mixed $preset): bool => ($preset['seat_role_slug'] ?? null) === $slug);
        $preset = $matches[$key] ?? null;

        return count($matches) === 1 && ($preset['target_archetype'] ?? null) === $key
            && ($preset['preset_key'] ?? null) === $key
            && isset($preset['grants']['org.seats.manage'])
            && in_array('org.seats.manage', $preset['permission_keys'] ?? [], true);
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
            $jcs = new JcsCanonicalizer();
            $decoded = json_decode($jcs->canonicalize($raw, zeroFloat: true), true, flags: JSON_THROW_ON_ERROR);
            $payload = array_diff_key($decoded, array_flip(['$schema', 'epoch_tag', 'catalog_sha256']));
            $hash = hash('sha256', $jcs->canonicalizeValue($payload, zeroFloat: true));
            if (($decoded['catalog_sha256'] ?? null) !== $hash || ($decoded['epoch_tag'] ?? null) !== substr($hash, 0, 16)) {
                return null;
            }
        } catch (Throwable) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }
}
