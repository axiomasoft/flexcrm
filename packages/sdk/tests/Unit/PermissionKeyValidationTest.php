<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Tests\Unit;

use Closure;
use FlexCrm\Sdk\Access\FieldAccessMode;
use FlexCrm\Sdk\Access\PermissionDefinition;
use FlexCrm\Sdk\Access\RolePresetGrant;
use FlexCrm\Sdk\Placements\AppPlacementDescriptor;
use FlexCrm\Sdk\Placements\PlacementSlot;
use FlexCrm\Sdk\Placements\PlacementSurfaceMode;
use FlexCrm\Sdk\Settings\SettingDefinition;
use FlexCrm\Sdk\Settings\SettingsScopeLevel;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PermissionKeyValidationTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function validPermissionKeys(): iterable
    {
        yield 'sales deals read' => ['sales.deals.read', 'sales'];
        yield 'move stage' => ['sales.deal.move_stage', 'sales'];
        yield 'vertical' => ['vert_construction.ks2_acts.sign', 'vert_construction'];
        yield 'smart process' => ['sp.equipment_rental.update', 'sp'];
        yield 'aifina' => ['aifina.invoices.export', 'aifina'];
    }

    #[DataProvider('validPermissionKeys')]
    public function test_valid_three_segment_permission_keys(string $key, string $domain): void
    {
        $definition = new PermissionDefinition($key, $domain, 'Title', 'Description');

        self::assertSame($key, $definition->key);
        self::assertSame($domain, $definition->domain);
        self::assertSame(['account', 'company', 'department', 'resource'], $definition->supportedScopes);
        self::assertNull($definition->requiredAppSlot);
        self::assertFalse($definition->sensitive);
    }

    public function test_permission_definition_with_app_slot_and_custom_scopes(): void
    {
        $definition = new PermissionDefinition(
            key: 'vert_construction.ks2_acts.sign',
            domain: 'vert_construction',
            title: 'Sign KS-2 acts',
            description: 'Allows signing KS-2 acceptance acts.',
            supportedScopes: ['company', 'project', 'own'],
            requiredAppSlot: 'app:construction_external',
            sensitive: true,
        );

        self::assertSame('app:construction_external', $definition->requiredAppSlot);
        self::assertTrue($definition->sensitive);
    }

    /**
     * @return iterable<string, array{Closure(): PermissionDefinition}>
     */
    public static function invalidPermissionDefinitions(): iterable
    {
        yield 'two segments' => [static fn (): PermissionDefinition => new PermissionDefinition('sales.read', 'sales', 'T', 'D')];
        yield 'four segments' => [static fn (): PermissionDefinition => new PermissionDefinition('sales.deals.read.all', 'sales', 'T', 'D')];
        yield 'uppercase' => [static fn (): PermissionDefinition => new PermissionDefinition('Sales.deals.read', 'Sales', 'T', 'D')];
        yield 'domain mismatch' => [static fn (): PermissionDefinition => new PermissionDefinition('sales.deals.read', 'tasks', 'T', 'D')];
        yield 'empty title' => [static fn (): PermissionDefinition => new PermissionDefinition('sales.deals.read', 'sales', ' ', 'D')];
        yield 'empty description' => [static fn (): PermissionDefinition => new PermissionDefinition('sales.deals.read', 'sales', 'T', '')];
        yield 'empty scopes' => [static fn (): PermissionDefinition => new PermissionDefinition('sales.deals.read', 'sales', 'T', 'D', [])];
        yield 'duplicate scopes' => [static fn (): PermissionDefinition => new PermissionDefinition('sales.deals.read', 'sales', 'T', 'D', ['company', 'company'])];
        yield 'malformed scope' => [static fn (): PermissionDefinition => new PermissionDefinition('sales.deals.read', 'sales', 'T', 'D', ['Company'])];
        yield 'nested app slot' => [static fn (): PermissionDefinition => new PermissionDefinition('sales.deals.read', 'sales', 'T', 'D', requiredAppSlot: 'app:construction:external_seat')];
        yield 'bare app slot' => [static fn (): PermissionDefinition => new PermissionDefinition('sales.deals.read', 'sales', 'T', 'D', requiredAppSlot: 'construction')];
    }

    /**
     * @param Closure(): PermissionDefinition $factory
     */
    #[DataProvider('invalidPermissionDefinitions')]
    public function test_invalid_permission_definition_is_rejected(Closure $factory): void
    {
        $this->expectException(InvalidArgumentException::class);

        $factory();
    }

    public function test_all_field_access_modes(): void
    {
        self::assertSame(
            ['editable', 'read_only', 'masked', 'hidden'],
            array_map(static fn (FieldAccessMode $mode): string => $mode->value, FieldAccessMode::cases()),
        );
        self::assertSame(FieldAccessMode::EDITABLE, FieldAccessMode::from('editable'));
        self::assertSame(FieldAccessMode::READ_ONLY, FieldAccessMode::from('read_only'));
        self::assertSame(FieldAccessMode::MASKED, FieldAccessMode::from('masked'));
        self::assertSame(FieldAccessMode::HIDDEN, FieldAccessMode::from('hidden'));

        self::assertTrue(FieldAccessMode::EDITABLE->allowsWrite());
        self::assertFalse(FieldAccessMode::READ_ONLY->allowsWrite());
        self::assertTrue(FieldAccessMode::READ_ONLY->exposesRawValue());
        self::assertFalse(FieldAccessMode::MASKED->exposesRawValue());
        self::assertFalse(FieldAccessMode::HIDDEN->exposesRawValue());
    }

    public function test_role_preset_grant_validation(): void
    {
        $grant = new RolePresetGrant('sales_manager', ['sales.deals.read', 'sales.deal.move_stage'], assignByDefault: true);
        self::assertSame(['sales.deals.read', 'sales.deal.move_stage'], $grant->permissionKeys);
        self::assertTrue($grant->assignByDefault);

        $emptyGrant = new RolePresetGrant('guest_viewer', []);
        self::assertSame([], $emptyGrant->permissionKeys);
        self::assertFalse($emptyGrant->assignByDefault);

        $this->assertThrows(static fn (): RolePresetGrant => new RolePresetGrant('super_admin', ['sales.deals.read']));
        $this->assertThrows(static fn (): RolePresetGrant => new RolePresetGrant('account_owner', ['sales.deals.read']));
        $this->assertThrows(static fn (): RolePresetGrant => new RolePresetGrant('Sales Manager', ['sales.deals.read']));
        $this->assertThrows(static fn (): RolePresetGrant => new RolePresetGrant('sales_manager', [1 => 'sales.deals.read'])); // @phpstan-ignore argument.type
        $this->assertThrows(static fn (): RolePresetGrant => new RolePresetGrant('sales_manager', ['sales.read']));
        $this->assertThrows(static fn (): RolePresetGrant => new RolePresetGrant('sales_manager', ['sales.deals.read', 'sales.deals.read']));
    }

    public function test_aifina_federated_sibling_placement(): void
    {
        $placement = new AppPlacementDescriptor(
            placementId: 'aifina.nav.accounting',
            appSlug: 'aifina',
            slot: PlacementSlot::LEFT_NAV_APPS,
            surfaceMode: PlacementSurfaceMode::FEDERATED_SIBLING_SHELL,
            title: 'iFina',
            entrypoint: 'https://aifina.example.test/remoteEntry.js',
            requiredAppSlot: 'app:accounting',
            requiredPermission: 'aifina.ledger.read',
        );

        self::assertSame('aifina', $placement->appSlug);
        self::assertSame(PlacementSurfaceMode::FEDERATED_SIBLING_SHELL, $placement->surfaceMode);
        self::assertSame('app:accounting', $placement->requiredAppSlot);
        self::assertSame([], $placement->targetEntityTypes);
        self::assertSame(100, $placement->sortOrder);

        $tab = new AppPlacementDescriptor(
            placementId: 'aifina.deal.invoices',
            appSlug: 'aifina',
            slot: PlacementSlot::ENTITY_CARD_TAB,
            surfaceMode: PlacementSurfaceMode::FEDERATED_SIBLING_SHELL,
            title: 'Invoices',
            entrypoint: 'aifina/DealInvoicesTab',
            requiredAppSlot: 'app:accounting',
            targetEntityTypes: ['sales.deal', 'sp.equipment_rental'],
            sortOrder: 10,
        );
        self::assertTrue($tab->slot->isEntityScoped());
        self::assertSame(['sales.deal', 'sp.equipment_rental'], $tab->targetEntityTypes);

        $defaultTab = new AppPlacementDescriptor(
            placementId: 'aifina.entity.summary_tab',
            appSlug: 'aifina',
            slot: PlacementSlot::ENTITY_CARD_TAB,
            surfaceMode: PlacementSurfaceMode::SANDBOXED_IFRAME,
            title: 'Summary',
            entrypoint: 'https://aifina.example.test/embed/tab',
        );
        self::assertSame([], $defaultTab->targetEntityTypes);
        self::assertSame(PlacementSlot::ENTITY_CARD_TAB, $defaultTab->slot);
    }

    public function test_all_placement_slots_and_surface_modes(): void
    {
        self::assertCount(9, PlacementSlot::cases());
        self::assertSame(
            ['native_vue', 'sandboxed_iframe', 'server_action_modal', 'federated_sibling_shell'],
            array_map(static fn (PlacementSurfaceMode $mode): string => $mode->value, PlacementSurfaceMode::cases()),
        );
    }

    /**
     * @return iterable<string, array{Closure(): AppPlacementDescriptor}>
     */
    public static function invalidPlacements(): iterable
    {
        yield 'short placement id' => [static fn (): AppPlacementDescriptor => self::placement(placementId: 'ab')];
        yield 'uppercase placement id' => [static fn (): AppPlacementDescriptor => self::placement(placementId: 'Sales.nav')];
        yield 'hyphenated app slug' => [static fn (): AppPlacementDescriptor => self::placement(appSlug: 'ai-fina')];
        yield 'empty title' => [static fn (): AppPlacementDescriptor => self::placement(title: '')];
        yield 'entrypoint with space' => [static fn (): AppPlacementDescriptor => self::placement(entrypoint: 'sales/Deals Page')];
        yield 'iframe without https' => [static fn (): AppPlacementDescriptor => self::placement(mode: PlacementSurfaceMode::SANDBOXED_IFRAME, entrypoint: 'http://partner.test/app')];
        yield 'iframe bare https scheme' => [static fn (): AppPlacementDescriptor => self::placement(mode: PlacementSurfaceMode::SANDBOXED_IFRAME, entrypoint: 'https://')];
        yield 'iframe empty host with path' => [static fn (): AppPlacementDescriptor => self::placement(mode: PlacementSurfaceMode::SANDBOXED_IFRAME, entrypoint: 'https:///embed')];
        yield 'iframe invalid host' => [static fn (): AppPlacementDescriptor => self::placement(mode: PlacementSurfaceMode::SANDBOXED_IFRAME, entrypoint: 'https://bad_host/embed')];
        yield 'malformed app slot' => [static fn (): AppPlacementDescriptor => self::placement(appSlot: 'accounting')];
        yield 'two segment permission' => [static fn (): AppPlacementDescriptor => self::placement(permission: 'sales.read')];
        yield 'global slot with targets' => [static fn (): AppPlacementDescriptor => self::placement(targets: ['sales.deal'])];
        yield 'malformed target' => [static fn (): AppPlacementDescriptor => self::placement(slot: PlacementSlot::ENTITY_CARD_ACTION, targets: ['deal'])];
        yield 'duplicate target' => [static fn (): AppPlacementDescriptor => self::placement(slot: PlacementSlot::ENTITY_CARD_ACTION, targets: ['sales.deal', 'sales.deal'])];
        yield 'non-string target' => [static fn (): AppPlacementDescriptor => self::placement(slot: PlacementSlot::ENTITY_CARD_ACTION, targets: [42])];
        yield 'negative sort order' => [static fn (): AppPlacementDescriptor => self::placement(sortOrder: -1)];
    }

    /**
     * @param Closure(): AppPlacementDescriptor $factory
     */
    #[DataProvider('invalidPlacements')]
    public function test_invalid_placement_is_rejected(Closure $factory): void
    {
        $this->expectException(InvalidArgumentException::class);

        $factory();
    }

    public function test_setting_definition_defaults(): void
    {
        $definition = new SettingDefinition('sales.pipeline.lead_mode', ['type' => 'string', 'enum' => ['simple', 'full']], 'simple');

        self::assertSame(SettingsScopeLevel::ACCOUNT, $definition->minEditableLevel);
        self::assertSame(SettingsScopeLevel::USER, $definition->maxOverrideLevel);
        self::assertFalse($definition->secret);
        self::assertTrue($definition->clientVisible);

        $secret = new SettingDefinition('integrations.smtp.password', ['type' => 'string'], null, secret: true, clientVisible: false);
        self::assertTrue($secret->secret);
        self::assertFalse($secret->clientVisible);

        $sameLevel = new SettingDefinition('notifications.quiet_hours.enabled', ['type' => 'boolean'], false, SettingsScopeLevel::USER, SettingsScopeLevel::USER);
        self::assertSame(SettingsScopeLevel::USER, $sameLevel->minEditableLevel);
    }

    public function test_secret_setting_must_not_be_client_visible(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $_ = new SettingDefinition('integrations.smtp.password', ['type' => 'string'], null, secret: true, clientVisible: true);
    }

    public function test_min_editable_level_must_not_be_below_max_override_level(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $_ = new SettingDefinition(
            'sales.pipeline.lead_mode',
            ['type' => 'string'],
            'simple',
            minEditableLevel: SettingsScopeLevel::USER,
            maxOverrideLevel: SettingsScopeLevel::ACCOUNT,
        );
    }

    public function test_setting_definition_rejects_malformed_key_or_schema(): void
    {
        $this->assertThrows(static fn (): SettingDefinition => new SettingDefinition('lead_mode', ['type' => 'string'], 'x'));
        $this->assertThrows(static fn (): SettingDefinition => new SettingDefinition('Sales.pipeline.lead_mode', ['type' => 'string'], 'x'));
        $this->assertThrows(static fn (): SettingDefinition => new SettingDefinition('a.b.c.d.e.f', ['type' => 'string'], 'x'));
        $this->assertThrows(static fn (): SettingDefinition => new SettingDefinition('sales.pipeline.lead_mode', ['string'], 'x')); // @phpstan-ignore argument.type
    }

    /**
     * @param array<mixed> $targets
     */
    private static function placement(
        string $placementId = 'sales.nav.deals',
        string $appSlug = 'sales',
        PlacementSlot $slot = PlacementSlot::LEFT_NAV_PRIMARY,
        PlacementSurfaceMode $mode = PlacementSurfaceMode::NATIVE_VUE,
        string $title = 'Deals',
        string $entrypoint = 'sales/DealsPage',
        ?string $appSlot = null,
        ?string $permission = null,
        array $targets = [],
        int $sortOrder = 100,
    ): AppPlacementDescriptor {
        return new AppPlacementDescriptor($placementId, $appSlug, $slot, $mode, $title, $entrypoint, $appSlot, $permission, $targets, $sortOrder); // @phpstan-ignore argument.type
    }

    /**
     * @param Closure(): mixed $factory
     */
    private function assertThrows(Closure $factory): void
    {
        try {
            $factory();
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);

            return;
        }

        self::fail('Expected InvalidArgumentException was not thrown.');
    }
}
