<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Tests\Unit;

use FlexCMS\Foundation\Settings\Exceptions\SettingSecretDowngradeException;
use FlexCMS\Panels\Data\ScopePath;
use FlexCMS\Panels\Data\ScopeRef;
use FlexCMS\Panels\Registries\SettingsSchemaRegistry;
use FlexCMS\Sdk\Settings\CrmSettingsHierarchy;
use FlexCMS\Sdk\Settings\SettingsScopeLevel;
use FlexCrm\Modules\Organization\Infrastructure\OrganizationModuleManifest;
use FlexCrm\Modules\Settings\Domain\Services\SettingsCascadeResolver;
use FlexCrm\Modules\Settings\Infrastructure\Panels\CrmSettingsSchemaRegistrar;
use FlexCrm\Modules\Settings\Infrastructure\Persistence\PgSettingDefinitionRepository;
use FlexCrm\Modules\Settings\Infrastructure\SettingsModuleManifest;
use FlexCrm\Verticals\Construction\Infrastructure\Sdk\ConstructionSettingsContributor;
use FlexCrm\Verticals\Hospitality\Infrastructure\Sdk\HospitalitySettingsContributor;
use PHPUnit\Framework\TestCase;

final class SettingsHierarchyAndPanelsRegistryTest extends TestCase
{
    public function test_crm_settings_hierarchy_uses_global_root(): void
    {
        $hierarchy = new CrmSettingsHierarchy();
        $resolver = new SettingsCascadeResolver();

        self::assertSame('global', $hierarchy->defaultLevel());
        self::assertSame(
            ['global', 'plan_app', 'account', 'company', 'department', 'active_role', 'user'],
            $hierarchy->levels(),
        );
        self::assertSame('global', $resolver->hierarchy()->defaultLevel());
        self::assertTrue($hierarchy->canOverride('company', 'global'));
        self::assertTrue($hierarchy->canOverride('user', 'active_role'));
        self::assertFalse($hierarchy->canOverride('account', 'company'));
    }

    public function test_registrar_bridges_contributors_into_panels_settings_schema_registry(): void
    {
        $registrar = new CrmSettingsSchemaRegistrar();
        $registry = new SettingsSchemaRegistry();

        $registrar->registerContributors($registry, [
            new OrganizationModuleManifest(),
            new SettingsModuleManifest(),
            new ConstructionSettingsContributor(),
            new HospitalitySettingsContributor(),
        ]);

        self::assertContains('org', $registry->namespaces());
        self::assertContains('ai', $registry->namespaces());

        self::assertTrue($registry->isSecret('org', 'webhook.signing_secret'));
        self::assertFalse($registry->isPublicSafe('org', 'webhook.signing_secret'));
        self::assertTrue($registry->isPublicSafe('org', 'locale.default'));
        self::assertFalse($registry->isSecret('org', 'locale.default'));

        self::assertSame(
            ['account', 'company', 'department', 'active_role', 'user'],
            $registry->allowedLevels('org', 'locale.default'),
        );
        self::assertSame(
            ['account', 'company'],
            $registry->allowedLevels('org', 'webhook.signing_secret'),
        );

        $companyPath = new ScopePath([
            ScopeRef::global(),
            ScopeRef::scoped('account', '0194f3a0-0001-7000-8000-000000000001'),
            ScopeRef::scoped('company', '0194f3a0-0001-7000-8000-000000000001', '0194f3a0-0002-7000-8000-000000000002'),
        ]);
        $userPath = new ScopePath([
            ScopeRef::global(),
            ScopeRef::scoped('user', '0194f3a0-0001-7000-8000-000000000001', '0194f3a0-0003-7000-8000-000000000003'),
        ]);

        self::assertTrue($registry->validateScopePath('org', 'webhook.signing_secret', $companyPath));
        self::assertFalse($registry->validateScopePath('org', 'webhook.signing_secret', $userPath));

        $this->expectException(SettingSecretDowngradeException::class);
        $registry->resolveFlagsForWrite(
            scopeType: 'company',
            namespace: 'org',
            settingKey: 'webhook.signing_secret',
            requestedSecret: false,
        );
    }

    public function test_definition_repository_accepts_global_and_legacy_system_scope_names(): void
    {
        $method = new \ReflectionMethod(PgSettingDefinitionRepository::class, 'scopeFromName');
        self::assertSame(SettingsScopeLevel::GLOBAL, $method->invoke(null, 'global'));
        self::assertSame(SettingsScopeLevel::GLOBAL, $method->invoke(null, 'system'));
        self::assertSame(SettingsScopeLevel::COMPANY, $method->invoke(null, 'company'));
        self::assertNull($method->invoke(null, 'unknown'));
    }
}
