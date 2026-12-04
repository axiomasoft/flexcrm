<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Infrastructure\AiFina;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Sdk\Access\PermissionCatalogContributor;
use FlexCrm\Sdk\Access\PermissionDefinition;
use FlexCrm\Sdk\Access\RolePresetGrant;
use FlexCrm\Sdk\Entity\DiscussionProfile;
use FlexCrm\Sdk\Entity\DriveProfile;
use FlexCrm\Sdk\Entity\EntityTypeDescriptor;
use FlexCrm\Sdk\Entity\EntityTypeKey;
use FlexCrm\Sdk\Entity\RetentionProfile;
use FlexCrm\Sdk\Federation\FederatedModule;
use FlexCrm\Sdk\Placements\AppPlacementDescriptor;
use FlexCrm\Sdk\Placements\PlacementSlot;
use FlexCrm\Sdk\Placements\PlacementSurfaceMode;
use FlexCrm\Sdk\Settings\ModuleSettingsContributor;
use FlexCrm\Sdk\Settings\SettingDefinition;
use FlexCrm\Sdk\Settings\SettingsScopeLevel;
use RuntimeException;

/**
 * Canonical 1st-Party Sibling Federated Manifest for `iFina` (`axiomasoft.aifina`, `ADR-N22`, `ADR-N24`, `CF-22`).
 *
 * - Sole commercial owner of `tariff_slot = 'app:accounting'` (`hybrid_base_plus_seats`, `owner_bypass_forbidden = true`).
 * - Billed inside `OrderGroup #1` alongside FlexCRM core and native verticals (`revenue_share_bps = 0`,
 *   co-termed on account `anchor_at`, zero marketplace commission).
 * - Hydrates permissions, role presets (`aifina.chief_accountant`, `aifina.accountant`, `aifina.finance_auditor`),
 *   federated entity types, unified-shell placements (`native_packman_panel` + `declarative_sdui`), and pinned MCP tool
 *   digests directly from the single canonical `modules/crm/VerticalHost/manifests/aifina/app-manifest.v2.json`.
 */
final readonly class AiFinaFederatedManifest implements FederatedModule
{
    public const string APP_CODE = 'axiomasoft.aifina';
    public const string APP_SLUG = 'aifina';
    public const string TARIFF_SLOT = 'app:accounting';
    public const string TRUST_TIER = 'first_party_sibling';
    public const string DELIVERY_TIER = 'external_app';
    public const string LICENSING_MODE = 'hybrid_base_plus_seats';
    public const string MIN_TARIFF_FEATURE = 'accounting.aifina_federation.enabled';
    public const string OAUTH_AUDIENCE = 'https://aifina.internal.flex1.ru';
    public const string MCP_RESOURCE_INDICATOR = 'https://aifina.internal.flex1.ru/mcp';
    public const string PROXYMA_PROFILE = 'aifina_mtls_sibling';
    public const string PII_POLICY = 'certified_ru_processor_dpa';
    public const int ORDER_GROUP_NUMBER = 1;
    public const int PARTNER_REVENUE_SHARE_BPS = 0;

    public const array ROLE_PRESET_KEYS = [
        'chief_accountant' => 'aifina.chief_accountant',
        'accountant' => 'aifina.accountant',
        'finance_auditor' => 'aifina.finance_auditor',
    ];

    private const array PERMISSION_TEXTS = [
        'aifina.ledger.read' => [
            'Read iFina general ledger and balances',
            'View general ledger postings, trial balance, and counterparty settlement balances in iFina.',
        ],
        'aifina.reconciliation.read' => [
            'Read iFina invoices and reconciliation acts',
            'View iFina accounting invoices, reconciliation acts, and discrepancy statuses.',
        ],
        'aifina.reconciliation.manage' => [
            'Manage iFina counterparty reconciliations',
            'Initiate and resolve counterparty reconciliation acts in iFina.',
        ],
        'aifina.payments.draft' => [
            'Create iFina payment order drafts',
            'Create unsigned payment order drafts in iFina awaiting human signature.',
        ],
        'aifina.settings.manage' => [
            'Manage iFina integration settings',
            'Configure legal-entity mappings, chart-of-accounts bindings, and reconciliation alerts.',
        ],
    ];

    private const array ENTITY_DISPLAY_NAMES = [
        'aifina.invoice' => 'Счёт учёта iFina',
        'aifina.act_reconciliation' => 'Акт сверки iFina',
        'aifina.posting_journal' => 'Бухгалтерская проводка iFina',
    ];

    public function __construct(
        private ?string $manifestJsonPath = null,
        private JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
    ) {}

    #[\NoDiscard]
    public function manifestPath(): string
    {
        return $this->manifestJsonPath
            ?? dirname(__DIR__, 5).'/crm/VerticalHost/manifests/aifina/app-manifest.v2.json';
    }

    /**
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function readManifestJson(): array
    {
        $path = $this->manifestPath();
        if (! is_file($path)) {
            throw new RuntimeException(sprintf('iFina app-manifest.v2.json not found at "%s".', $path));
        }
        $raw = file_get_contents($path);
        if (! is_string($raw) || trim($raw) === '') {
            throw new RuntimeException(sprintf('Unable to read iFina app-manifest.v2.json at "%s".', $path));
        }

        $canonical = $this->canonicalizer->canonicalize($raw, true);
        /** @var mixed $decoded */
        $decoded = json_decode($canonical, true, 64, JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            throw new RuntimeException('iFina app-manifest.v2.json must decode to an object.');
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    public function appCode(): string
    {
        return self::APP_CODE;
    }

    public function appSlug(): string
    {
        return self::APP_SLUG;
    }

    public function displayName(): string
    {
        return 'iFina Бухгалтерия и Учёт';
    }

    public function trustTier(): string
    {
        return self::TRUST_TIER;
    }

    public function tariffSlot(): string
    {
        return self::TARIFF_SLOT;
    }

    public function requiresPersonalAppSeat(): bool
    {
        return true;
    }

    /**
     * Canonical dot-notation role preset metadata (`aifina.chief_accountant`, `aifina.accountant`, `aifina.finance_auditor`)
     * hydrated from `app-manifest.v2.json`.
     *
     * @return array<string, array{preset_key: string, seat_kind: string, tariff_slot: string, requires_app_seat: bool, scope_ceiling: string, grants: list<string>}>
     */
    #[\NoDiscard]
    public function presetMetadata(): array
    {
        $manifest = $this->readManifestJson();
        $presets = $manifest['permissions']['role_presets'] ?? [];
        if (! is_array($presets)) {
            return [];
        }

        $out = [];
        foreach ($presets as $preset) {
            if (! is_array($preset)) {
                continue;
            }
            $dotKey = (string) ($preset['key'] ?? '');
            if ($dotKey === '') {
                continue;
            }
            $slug = str_replace('.', '_', $dotKey);
            $rawGrants = is_array($preset['grants'] ?? null) ? $preset['grants'] : [];
            $grants = array_values(array_map(strval(...), $rawGrants));
            $out[$slug] = [
                'preset_key' => $dotKey,
                'seat_kind' => (string) ($preset['seat_kind'] ?? 'internal_crm_user'),
                'tariff_slot' => self::TARIFF_SLOT,
                'requires_app_seat' => true,
                'scope_ceiling' => in_array('aifina.settings.manage', $grants, true) ? 'holding_all' : 'holding_subtree',
                'grants' => $grants,
            ];
        }

        return $out;
    }

    public function permissions(): ?PermissionCatalogContributor
    {
        $manifest = $this->readManifestJson();
        $catalogRows = is_array($manifest['permissions']['catalog'] ?? null) ? $manifest['permissions']['catalog'] : [];
        $presetRows = is_array($manifest['permissions']['role_presets'] ?? null) ? $manifest['permissions']['role_presets'] : [];
        $presetMetadata = $this->presetMetadata();
        $texts = self::PERMISSION_TEXTS;

        $definitions = [];
        foreach ($catalogRows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $key = (string) ($row['key'] ?? '');
            if ($key === '') {
                continue;
            }
            $scopes = is_array($row['scope_support'] ?? null) && $row['scope_support'] !== []
                ? array_values(array_map(strval(...), $row['scope_support']))
                : ['company', 'holding_subtree', 'holding_all'];
            $riskClass = (string) ($row['risk_class'] ?? 'standard');
            [$title, $description] = $texts[$key] ?? [$key, $key];

            $definitions[] = new PermissionDefinition(
                key: $key,
                domain: self::APP_SLUG,
                title: $title,
                description: $description,
                supportedScopes: $scopes,
                requiredAppSlot: self::TARIFF_SLOT,
                sensitive: $riskClass !== 'standard',
            );
        }

        /**
         * Note: `RolePresetGrant::$presetSlug` enforces snake_case (`PRESET_SLUG_PATTERN`);
         * canonical dot-notation `aifina.*` preset keys are bound via `presetMetadata()['*']['preset_key']`.
         */
        $presetGrants = [];
        foreach ($presetRows as $preset) {
            if (! is_array($preset)) {
                continue;
            }
            $dotKey = (string) ($preset['key'] ?? '');
            if ($dotKey === '') {
                continue;
            }
            $rawGrants = is_array($preset['grants'] ?? null) ? $preset['grants'] : [];
            $presetGrants[] = new RolePresetGrant(
                presetSlug: str_replace('.', '_', $dotKey),
                permissionKeys: array_values(array_map(strval(...), $rawGrants)),
            );
        }

        return new readonly class($definitions, $presetGrants, $presetMetadata) implements PermissionCatalogContributor
        {
            /**
             * @param list<PermissionDefinition> $definitions
             * @param list<RolePresetGrant> $presetGrants
             * @param array<string, array<string, mixed>> $presetMetadata
             */
            public function __construct(
                private array $definitions,
                private array $presetGrants,
                private array $presetMetadata,
            ) {}

            public function permissions(): array
            {
                return $this->definitions;
            }

            public function rolePresetGrants(): array
            {
                return $this->presetGrants;
            }

            /**
             * @return array<string, array<string, mixed>>
             */
            public function presetMetadata(): array
            {
                return $this->presetMetadata;
            }
        };
    }

    public function settings(): ?ModuleSettingsContributor
    {
        return new readonly class implements ModuleSettingsContributor
        {
            public function settings(): array
            {
                return [
                    new SettingDefinition(
                        key: 'aifina.sync.auto_push_documents',
                        jsonSchema202012: ['type' => 'boolean'],
                        defaultValue: true,
                        minEditableLevel: SettingsScopeLevel::ACCOUNT,
                        maxOverrideLevel: SettingsScopeLevel::COMPANY,
                    ),
                    new SettingDefinition(
                        key: 'aifina.reconciliation.control_totals_enabled',
                        jsonSchema202012: ['type' => 'boolean'],
                        defaultValue: true,
                        minEditableLevel: SettingsScopeLevel::ACCOUNT,
                        maxOverrideLevel: SettingsScopeLevel::COMPANY,
                    ),
                ];
            }
        };
    }

    /**
     * @return array{
     *   order_group: int,
     *   seller_ref: string,
     *   trust_tier: string,
     *   tariff_slot: string,
     *   licensing_mode: string,
     *   co_termed_on_anchor_at: bool,
     *   revenue_share_bps: int,
     *   owner_bypass_forbidden: bool
     * }
     */
    #[\NoDiscard]
    public function commercialBinding(): array
    {
        return [
            'order_group' => self::ORDER_GROUP_NUMBER,
            'seller_ref' => self::APP_SLUG,
            'trust_tier' => self::TRUST_TIER,
            'tariff_slot' => self::TARIFF_SLOT,
            'licensing_mode' => self::LICENSING_MODE,
            'co_termed_on_anchor_at' => true,
            'revenue_share_bps' => self::PARTNER_REVENUE_SHARE_BPS,
            'owner_bypass_forbidden' => true,
        ];
    }

    /**
     * @return list<EntityTypeDescriptor>
     */
    public function federatedEntities(): array
    {
        $manifest = $this->readManifestJson();
        $entityRows = is_array($manifest['entity_types'] ?? null) ? $manifest['entity_types'] : [];
        $out = [];

        foreach ($entityRows as $spec) {
            if (! is_array($spec)) {
                continue;
            }
            $typeKey = (string) ($spec['type_key'] ?? '');
            if ($typeKey === '') {
                continue;
            }
            $retentionDays = (int) ($spec['privacy_retention']['statutory_retention_days'] ?? 1825);
            $hasDiscussion = is_array($spec['discussion_profile'] ?? null);
            $hasDrive = is_array($spec['drive_profile'] ?? null);

            $out[] = new EntityTypeDescriptor(
                typeKey: EntityTypeKey::fromString($typeKey),
                ownerCell: 'crm',
                qualifiedTable: 'integration.aifina_entity_links',
                displayName: self::ENTITY_DISPLAY_NAMES[$typeKey] ?? $typeKey,
                discussionProfile: new DiscussionProfile(enabled: $hasDiscussion),
                driveProfile: new DriveProfile(enabled: $hasDrive),
                retentionProfile: new RetentionProfile(
                    defaultLegalBasis: '402fz_art29',
                    supportsLegalHold402Fz: true,
                    minRetentionDays: $retentionDays,
                ),
                supportsBoards: false,
                supportsSavedViews: (bool) ($spec['supports_saved_views'] ?? false),
                requiredAppSlot: self::TARIFF_SLOT,
            );
        }

        return $out;
    }

    /**
     * @return list<AppPlacementDescriptor>
     */
    public function placements(): array
    {
        $manifest = $this->readManifestJson();
        $placementRows = is_array($manifest['placements'] ?? null) ? $manifest['placements'] : [];
        $out = [];

        foreach ($placementRows as $spec) {
            if (! is_array($spec)) {
                continue;
            }
            $placementCode = (string) ($spec['placement_code'] ?? '');
            if ($placementCode === '') {
                continue;
            }
            $slot = match ((string) ($spec['slot'] ?? '')) {
                'navigation.sidebar.item' => PlacementSlot::LEFT_NAV_APPS,
                'entity.card.sidebar' => PlacementSlot::ENTITY_TIMELINE_WIDGET,
                'entity.card.tab' => PlacementSlot::ENTITY_CARD_TAB,
                'settings.module.panel' => PlacementSlot::SETTINGS_SECTION,
                default => PlacementSlot::ENTITY_CARD_TAB,
            };
            $renderMode = (string) ($spec['render_mode'] ?? 'native_packman_panel');
            $surfaceMode = match ($renderMode) {
                'declarative_sdui' => PlacementSurfaceMode::NATIVE_VUE,
                'sandboxed_frame' => PlacementSurfaceMode::SANDBOXED_IFRAME,
                'headless_action' => PlacementSurfaceMode::SERVER_ACTION_MODAL,
                default => PlacementSurfaceMode::FEDERATED_SIBLING_SHELL,
            };
            $entrypoint = is_array($spec['sdui_source'] ?? null) && is_string($spec['sdui_source']['endpoint_path'] ?? null)
                ? $spec['sdui_source']['endpoint_path']
                : 'mfe://aifina/'.$placementCode;
            $requiredCaps = is_array($spec['access_gate']['required_capabilities'] ?? null)
                ? $spec['access_gate']['required_capabilities']
                : [];
            $targetEntityTypes = is_array($spec['target_filter']['entity_types'] ?? null)
                ? array_values(array_map(strval(...), $spec['target_filter']['entity_types']))
                : [];

            $out[] = new AppPlacementDescriptor(
                placementId: $placementCode,
                appSlug: self::APP_SLUG,
                slot: $slot,
                surfaceMode: $surfaceMode,
                title: (string) ($spec['i18n_title_key'] ?? $placementCode),
                entrypoint: $entrypoint,
                requiredAppSlot: self::TARIFF_SLOT,
                requiredPermission: isset($requiredCaps[0]) && is_string($requiredCaps[0]) ? $requiredCaps[0] : null,
                targetEntityTypes: $targetEntityTypes,
                sortOrder: (int) ($spec['priority'] ?? 100),
            );
        }

        return $out;
    }

    /**
     * @return array<string, string>
     */
    public function pinnedMcpTools(): array
    {
        $manifest = $this->readManifestJson();
        $pinnedList = $manifest['external_runtime']['external_mcp']['pinned_tools'] ?? [];
        if (! is_array($pinnedList)) {
            return [];
        }

        $map = [];
        foreach ($pinnedList as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $name = (string) ($entry['name'] ?? '');
            $sha = (string) ($entry['schema_sha256'] ?? '');
            if ($name !== '' && $sha !== '') {
                $map[$name] = 'jcs-sha256-v1:'.$sha;
            }
        }

        return $map;
    }
}
