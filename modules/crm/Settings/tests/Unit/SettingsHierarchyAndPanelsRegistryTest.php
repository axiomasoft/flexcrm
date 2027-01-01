<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Tests\Unit;

use Flex\Foundation\Settings\Exceptions\SettingSecretDowngradeException;
use Flex\Foundation\Settings\SettingsSchemaRegistry;
use Flex\Panels\Data\ScopePath;
use Flex\Panels\Data\ScopeRef;
use Flex\Panels\Registries\SettingsFormRegistry;
use FlexCrm\Sdk\Settings\CrmSettingsHierarchy;
use FlexCrm\Sdk\Settings\SettingDefinition;
use FlexCrm\Sdk\Settings\SettingsScopeLevel;
use FlexCrm\Modules\Organization\Infrastructure\OrganizationModuleManifest;
use FlexCrm\Modules\Settings\Domain\Services\SettingsCascadeResolver;
use FlexCrm\Modules\Settings\Infrastructure\Panels\CrmSettingsSchemaRegistrar;
use FlexCrm\Modules\Settings\Infrastructure\Persistence\PgSettingDefinitionRepository;
use FlexCrm\Modules\Settings\Infrastructure\SettingsModuleManifest;
use FlexCrm\Verticals\Construction\Infrastructure\Sdk\ConstructionSettingsContributor;
use FlexCrm\Verticals\Hospitality\Infrastructure\Sdk\HospitalitySettingsContributor;
use InvalidArgumentException;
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

    public function test_form_definitions_respect_the_host_schema_and_environment_locks(): void
    {
        $schema = new SettingsSchemaRegistry(['org.webhook.signing_secret']);
        $forms = new SettingsFormRegistry($schema);
        $definition = new SettingDefinition(
            key: 'org.webhook.signing_secret',
            jsonSchema202012: ['type' => 'string'],
            defaultValue: '',
            maxOverrideLevel: SettingsScopeLevel::COMPANY,
            secret: true,
            clientVisible: false,
        );
        $registered = (new CrmSettingsSchemaRegistrar())->registerDefinitions($forms, [$definition]);

        self::assertSame($forms, $registered);
        self::assertSame($schema, $registered->foundation());
        self::assertTrue($schema->isSecret('org', 'webhook.signing_secret'));
        self::assertFalse($forms->isPublicSafe('org', 'webhook.signing_secret'));
        self::assertSame(['account', 'company'], $forms->allowedLevels('org', 'webhook.signing_secret'));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('locked by environment configuration');
        $schema->resolveFlags('company', 'org', 'webhook.signing_secret', requestedSecret: true);
    }

    public function test_registrar_indexes_contributions_in_forms_and_foundation(): void
    {
        $registrar = new CrmSettingsSchemaRegistrar();
        $registry = new SettingsFormRegistry();

        $registrar->registerContributors($registry, [
            new OrganizationModuleManifest(),
            new SettingsModuleManifest(),
            new ConstructionSettingsContributor(),
            new HospitalitySettingsContributor(),
        ]);

        self::assertContains('org', $registry->namespaces());
        self::assertContains('ai', $registry->namespaces());

        self::assertTrue($registry->foundation()->isSecret('org', 'webhook.signing_secret'));
        self::assertFalse($registry->isPublicSafe('org', 'webhook.signing_secret'));
        self::assertTrue($registry->isPublicSafe('org', 'locale.default'));
        self::assertFalse($registry->foundation()->isSecret('org', 'locale.default'));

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
        $registry->foundation()->resolveFlags(
            scopeType: 'company',
            namespace: 'org',
            settingKey: 'webhook.signing_secret',
            requestedSecret: false,
        );
    }

    public function test_definition_repository_maps_the_persisted_system_scope_to_global(): void
    {
        $method = new \ReflectionMethod(PgSettingDefinitionRepository::class, 'scopeFromName');
        self::assertSame(SettingsScopeLevel::GLOBAL, $method->invoke(null, 'global'));
        self::assertSame(SettingsScopeLevel::GLOBAL, $method->invoke(null, 'system'));
        self::assertSame(SettingsScopeLevel::COMPANY, $method->invoke(null, 'company'));
        self::assertNull($method->invoke(null, 'unknown'));
    }
}
