<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Tests\Unit;

use AzGuard\Catalog\PermissionDefinition as AzGuardPermissionDefinition;
use AzGuard\Contracts\Sources\ProvidesPermissions;
use AzGuard\Kernel\Decision\PermissionAuthority;
use AzGuard\Panels\Panel;
use AzGuard\Panels\PanelSettings;
use AzGuard\Panels\Reads;
use AzGuard\Panels\StateRefresh;
use FlexCrm\Modules\Access\Application\Services\PermissionCatalogCompilationPass;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\CompiledPermissionCatalogSource;
use FlexCrm\Modules\Access\Infrastructure\Catalog\AccessControlPermissionContributor;
use FlexCrm\Modules\Access\Infrastructure\Catalog\WireInfrastructurePermissionContributor;
use PHPUnit\Framework\TestCase;

final class CompiledPermissionCatalogSourceTest extends TestCase
{
    public function test_implements_azguard_provides_permissions_from_compiled_php_file(): void
    {
        $catalog = (new PermissionCatalogCompilationPass())->compile(
            [
                new AccessControlPermissionContributor(),
                new WireInfrastructurePermissionContributor(),
            ],
            [
                'Access' => ['access', 'wire', 'webhooks'],
            ],
        );

        $tmpFile = sys_get_temp_dir().'/access_catalog_test_'.bin2hex(random_bytes(4)).'.php';
        file_put_contents($tmpFile, "<?php\n\ndeclare(strict_types=1);\n\nreturn ".var_export($catalog->toArray(), true).";\n");

        try {
            $source = CompiledPermissionCatalogSource::fromPhpFile($tmpFile);

            self::assertInstanceOf(ProvidesPermissions::class, $source);
            self::assertSame('flexcrm.compiled_catalog', $source->id());
            self::assertFalse($source->isDynamic());

            $panel = new Panel(
                id: 'crm',
                label: 'CRM',
                default: true,
                settings: new PanelSettings(null, null, 300, 1, Reads::Primary, StateRefresh::Request, false, []),
                subjectModels: [],
                pluginIds: [],
            );

            $byKey = [];
            foreach ($source->permissions($panel) as $definition) {
                self::assertInstanceOf(AzGuardPermissionDefinition::class, $definition);
                $byKey[$definition->local] = $definition;
            }

            self::assertArrayHasKey('access.roles.manage', $byKey);
            self::assertSame(PermissionAuthority::Grants, $byKey['access.roles.manage']->authority);

            self::assertArrayHasKey('wire.crm.access_evaluate', $byKey);
            self::assertSame(PermissionAuthority::Policy, $byKey['wire.crm.access_evaluate']->authority);

            $entry = $source->entryFor('access.roles.manage');
            self::assertNotNull($entry);
            self::assertTrue($entry->isSystemCapability);
            self::assertSame('plan:base', $entry->tariffSlot);
            self::assertFalse($entry->requiresAppSeat);
        } finally {
            @unlink($tmpFile);
        }
    }
}
