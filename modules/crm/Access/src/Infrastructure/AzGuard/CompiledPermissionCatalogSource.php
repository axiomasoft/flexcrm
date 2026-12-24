<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\AzGuard;

use AzGuard\Catalog\PermissionDefinition as AzGuardPermissionDefinition;
use AzGuard\Contracts\Sources\ProvidesPermissions;
use AzGuard\Kernel\Decision\PermissionAuthority;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Panels\Panel;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use RuntimeException;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionCatalog;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionEntry;

/**
 * AzGuard SPI `ProvidesPermissions` adapter backed by AOT `bootstrap/cache/access_catalog.php` (`ADR-N17`).
 * Strictly static (`isDynamic(): false`) with zero SQL/Redis runtime I/O.
 */
final readonly class CompiledPermissionCatalogSource implements ProvidesPermissions
{
    public const string SOURCE_ID = 'flexcrm.compiled_catalog';

    public function __construct(
        private CompiledPermissionCatalog $catalog,
    ) {}

    public static function fromPhpFile(string $cachePath): self
    {
        return new self(CompiledPermissionCatalog::fromPhpFile($cachePath));
    }

    public static function fromPublishedFile(string $path): self
    {
        $jcs = new JcsCanonicalizer();
        $raw = is_file($path) ? file_get_contents($path) : false;
        if ($raw === false) {
            throw new RuntimeException('Published permission catalog unavailable.');
        }
        $data = json_decode($jcs->canonicalize($raw, zeroFloat: true), true, flags: JSON_THROW_ON_ERROR);
        $payload = array_diff_key($data, array_flip(['$schema', 'epoch_tag', 'catalog_sha256']));
        $hash = hash('sha256', $jcs->canonicalizeValue($payload, zeroFloat: true));
        if (($data['catalog_sha256'] ?? null) !== $hash || ($data['epoch_tag'] ?? null) !== substr($hash, 0, 16)) {
            throw new RuntimeException('Invalid published permission catalog.');
        }

        return new self(CompiledPermissionCatalog::fromArray($data));
    }

    public function id(): string
    {
        return self::SOURCE_ID;
    }

    public function isDynamic(): bool
    {
        return false;
    }

    /**
     * @return iterable<AzGuardPermissionDefinition>
     */
    public function permissions(Panel $panel, ?TenantRef $tenant = null): iterable
    {
        $definitions = [];
        $seen = [];
        foreach ($this->catalog->allPermissions() as $entry) {
            $authority = $entry->grantableToCustomRoles
                ? PermissionAuthority::Grants
                : PermissionAuthority::Policy;
            $definitions[] = new AzGuardPermissionDefinition(
                local: $entry->key,
                authority: $authority,
                label: $entry->title,
                group: $entry->domain,
                description: $entry->description,
            );
            $seen[$entry->key] = true;
            foreach ($entry->legacyAliases as $alias) {
                if (!isset($seen[$alias])) {
                    $definitions[] = new AzGuardPermissionDefinition(
                        local: $alias,
                        authority: $authority,
                        label: $entry->title,
                        group: $entry->domain,
                        description: $entry->description,
                    );
                    $seen[$alias] = true;
                }
            }
        }

        return $definitions;
    }

    public function entryFor(string $permissionKey): ?CompiledPermissionEntry
    {
        return $this->catalog->get($permissionKey);
    }

    public function catalog(): CompiledPermissionCatalog
    {
        return $this->catalog;
    }
}
