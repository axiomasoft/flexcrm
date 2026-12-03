<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\AzGuard;

use AzGuard\Catalog\PermissionDefinition as AzGuardPermissionDefinition;
use AzGuard\Contracts\Sources\ProvidesPermissions;
use AzGuard\Kernel\Decision\PermissionAuthority;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Panels\Panel;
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
        foreach ($this->catalog->allPermissions() as $entry) {
            $definitions[] = new AzGuardPermissionDefinition(
                local: $entry->key,
                authority: $entry->grantableToCustomRoles
                    ? PermissionAuthority::Grants
                    : PermissionAuthority::Policy,
                label: $entry->title,
                group: $entry->domain,
                description: $entry->description,
            );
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
