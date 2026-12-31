<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Infrastructure\AiFina;

use FlexCMS\Kernel\Json\JcsCanonicalizer;
use FlexCMS\Sdk\Access\PermissionCatalogContributor;
use FlexCMS\Sdk\Access\PermissionDefinition;
use FlexCMS\Sdk\Access\RolePresetGrant;
use FlexCrm\Sdk\Entity\DiscussionProfile;
use FlexCrm\Sdk\Entity\DriveProfile;
use FlexCMS\Sdk\Entity\EntityTypeDescriptor;
use FlexCMS\Sdk\Entity\EntityTypeKey;
use FlexCMS\Sdk\Entity\RetentionProfile;
use FlexCrm\Sdk\Federation\FederatedModule;
use FlexCMS\Sdk\Placements\AppPlacementDescriptor;
use FlexCMS\Sdk\Placements\PlacementSlot;
use FlexCMS\Sdk\Placements\PlacementSurfaceMode;
use FlexCMS\Sdk\Settings\ModuleSettingsContributor;
use FlexCMS\Sdk\Settings\SettingDefinition;
use FlexCMS\Sdk\Settings\SettingsScopeLevel;
use RuntimeException;

/**
 * Canonical 1st-Party Sibling Federated Manifest for `iFina` (`axiomasoft.aifina`, `ADR-N22`, `ADR-N24`, `CF-22`).
 *
 * - Sole commercial owner of `tariff_slot = 'app:accounting'` (`hybrid_base_plus_seats`, `owner_bypass_forbidden = true`).
 * - Billed inside `OrderGroup #1` alongside FlexCRM core and native verticals (`revenue_share_bps = 0`,
 *   co-termed on account `anchor_at`, zero marketplace commission).
 * - Self-contained inside `CELL=central` (`S10` cell isolation: zero cross-cell filesystem reads).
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

    private const string CANONICAL_APP_MANIFEST_JSON = <<<'JSON'
{
  "manifest_schema_version": "2.0",
  "app_code": "axiomasoft.aifina",
  "slug": "aifina",
  "version": "2.4.0",
  "delivery_tier": "external_app",
  "trust_tier": "first_party_sibling",
  "tariff_slot": "app:accounting",
  "companion_external_slot": null,
  "rest_prefix": null,
  "display": {
    "title_i18n_key": "apps.aifina.title",
    "description_i18n_key": "apps.aifina.description",
    "category": "finance_accounting",
    "icon": "landmark-ledger"
  },
  "licensing": {
    "mode": "hybrid_base_plus_seats",
    "min_seats": 1,
    "max_seats": null,
    "grace_period_days": 14,
    "owner_bypass_forbidden": true
  },
  "database": null,
  "php_entrypoints": null,
  "permissions": {
    "requires_app_seat": true,
    "catalog": [
      {
        "key": "aifina.ledger.read",
        "scope_support": ["company", "holding_subtree", "holding_all"],
        "fls_fields": ["balance_minor", "overdue_minor", "journal_entries"]
      },
      {
        "key": "aifina.reconciliation.read",
        "scope_support": ["company", "holding_subtree", "holding_all"],
        "fls_fields": ["reconciliation_diff_minor", "act_pdf_ref"]
      },
      {
        "key": "aifina.reconciliation.manage",
        "scope_support": ["company", "holding_subtree"],
        "fls_fields": [],
        "risk_class": "sensitive"
      },
      {
        "key": "aifina.payments.draft",
        "scope_support": ["company"],
        "fls_fields": ["payment_amount_minor", "recipient_account"],
        "risk_class": "critical"
      },
      {
        "key": "aifina.settings.manage",
        "scope_support": ["company", "holding_all"],
        "fls_fields": [],
        "risk_class": "sensitive"
      }
    ],
    "role_presets": [
      {
        "key": "aifina.chief_accountant",
        "seat_kind": "internal_crm_user",
        "grants": [
          "aifina.ledger.read",
          "aifina.reconciliation.read",
          "aifina.reconciliation.manage",
          "aifina.payments.draft",
          "aifina.settings.manage"
        ]
      },
      {
        "key": "aifina.accountant",
        "seat_kind": "internal_crm_user",
        "grants": [
          "aifina.ledger.read",
          "aifina.reconciliation.read",
          "aifina.reconciliation.manage",
          "aifina.payments.draft"
        ]
      },
      {
        "key": "aifina.finance_auditor",
        "seat_kind": "internal_crm_user",
        "grants": [
          "aifina.ledger.read",
          "aifina.reconciliation.read"
        ]
      }
    ]
  },
  "entity_types": [
    {
      "type_key": "aifina.invoice",
      "acl_authority_permission": "aifina.reconciliation.read",
      "searchable": true,
      "auditable": true,
      "supports_saved_views": false,
      "supports_approvals": false,
      "drive_profile": null,
      "discussion_profile": {
        "allow_redacted_badge_without_seat": true
      },
      "privacy_retention": {
        "erasure_strategy": "immutable_statutory_hold",
        "statutory_retention_days": 1825
      }
    },
    {
      "type_key": "aifina.act_reconciliation",
      "acl_authority_permission": "aifina.reconciliation.read",
      "searchable": true,
      "auditable": true,
      "supports_saved_views": false,
      "supports_approvals": true,
      "drive_profile": null,
      "discussion_profile": {
        "allow_redacted_badge_without_seat": true
      },
      "privacy_retention": {
        "erasure_strategy": "immutable_statutory_hold",
        "statutory_retention_days": 1825
      }
    },
    {
      "type_key": "aifina.posting_journal",
      "acl_authority_permission": "aifina.ledger.read",
      "searchable": false,
      "auditable": true,
      "supports_saved_views": false,
      "supports_approvals": false,
      "drive_profile": null,
      "discussion_profile": null,
      "privacy_retention": {
        "erasure_strategy": "immutable_statutory_hold",
        "statutory_retention_days": 1825
      }
    }
  ],
  "operations": {
    "mcp_protocol_revision": "2026-03-26",
    "mcp_tools": [
      {
        "name": "aifina_get_counterparty_balance",
        "required_permission": "aifina.ledger.read",
        "read_only": true,
        "destructive": false,
        "idempotent": true,
        "boundary_free_w9": true,
        "ui_resource_uri": null
      },
      {
        "name": "aifina_list_ledger_entries",
        "required_permission": "aifina.ledger.read",
        "read_only": true,
        "destructive": false,
        "idempotent": true,
        "boundary_free_w9": true,
        "ui_resource_uri": null
      },
      {
        "name": "aifina_reconcile_invoice_status",
        "required_permission": "aifina.reconciliation.read",
        "read_only": true,
        "destructive": false,
        "idempotent": true,
        "boundary_free_w9": true,
        "ui_resource_uri": null
      },
      {
        "name": "aifina_create_payment_order_draft",
        "required_permission": "aifina.payments.draft",
        "read_only": false,
        "destructive": false,
        "idempotent": true,
        "boundary_free_w9": true,
        "ui_resource_uri": null
      }
    ]
  },
  "placements": [
    {
      "placement_code": "aifina_main_nav",
      "slot": "navigation.sidebar.item",
      "i18n_title_key": "apps.aifina.nav.accounting",
      "icon": "landmark-ledger",
      "priority": 40,
      "access_gate": {
        "require_app_seat": true,
        "required_capabilities": ["aifina.ledger.read"],
        "min_tariff_feature": "accounting.aifina_federation.enabled"
      },
      "render_mode": "native_packman_panel"
    },
    {
      "placement_code": "aifina_counterparty_balance_widget",
      "slot": "entity.card.sidebar",
      "i18n_title_key": "apps.aifina.widget.counterparty_balance",
      "icon": "scale",
      "priority": 20,
      "target_filter": {
        "entity_types": ["sales.company"]
      },
      "access_gate": {
        "require_app_seat": true,
        "required_capabilities": ["aifina.ledger.read"],
        "min_tariff_feature": "accounting.aifina_federation.enabled"
      },
      "render_mode": "declarative_sdui",
      "sdui_source": {
        "proxyma_profile": "aifina_mtls_sibling",
        "endpoint_path": "/federated/v1/sdui/counterparty-balance",
        "timeout_ms": 1500
      }
    },
    {
      "placement_code": "aifina_company_reconciliation_tab",
      "slot": "entity.card.tab",
      "i18n_title_key": "apps.aifina.tab.reconciliation",
      "icon": "file-check-2",
      "priority": 50,
      "target_filter": {
        "entity_types": ["sales.company"]
      },
      "access_gate": {
        "require_app_seat": true,
        "required_capabilities": ["aifina.reconciliation.read"],
        "min_tariff_feature": "accounting.aifina_federation.enabled"
      },
      "render_mode": "native_packman_panel"
    },
    {
      "placement_code": "aifina_deal_postings_tab",
      "slot": "entity.card.tab",
      "i18n_title_key": "apps.aifina.tab.deal_postings",
      "icon": "receipt-russian-ruble",
      "priority": 55,
      "target_filter": {
        "entity_types": ["sales.deal"]
      },
      "access_gate": {
        "require_app_seat": true,
        "required_capabilities": ["aifina.ledger.read"],
        "min_tariff_feature": "accounting.aifina_federation.enabled"
      },
      "render_mode": "native_packman_panel"
    },
    {
      "placement_code": "aifina_ks2_accounting_tab",
      "slot": "entity.card.tab",
      "i18n_title_key": "apps.aifina.tab.ks2_accounting",
      "icon": "building-2",
      "priority": 60,
      "target_filter": {
        "entity_types": ["construction.ks2_act"]
      },
      "access_gate": {
        "require_app_seat": true,
        "required_capabilities": ["aifina.ledger.read"],
        "min_tariff_feature": "accounting.aifina_federation.enabled"
      },
      "render_mode": "native_packman_panel"
    },
    {
      "placement_code": "aifina_settings_panel",
      "slot": "settings.module.panel",
      "i18n_title_key": "apps.aifina.settings.title",
      "icon": "sliders-horizontal",
      "priority": 30,
      "access_gate": {
        "require_app_seat": true,
        "required_capabilities": ["aifina.settings.manage"],
        "min_tariff_feature": "accounting.aifina_federation.enabled"
      },
      "render_mode": "native_packman_panel"
    }
  ],
  "event_wiring": {
    "publishes_core_contracts": [
      "aifina.posting.confirmed.v1",
      "aifina.payment.reconciled.v1",
      "aifina.reconciliation.discrepancy.v1"
    ],
    "subscribes_core_contracts": [
      "core.finance.document_ready.v1",
      "billing.subledger.journal_ready.v1"
    ]
  },
  "blueprint_pack": null,
  "external_runtime": {
    "auth_strategy": "mtls_hmac_proxyma",
    "webhook_endpoint_profile": "aifina_mtls_sibling",
    "pii_policy": "certified_ru_processor_dpa",
    "external_mcp": {
      "transport": "streamable_http",
      "endpoint_url": "https://aifina.internal.flex1.ru/mcp",
      "resource_indicator": "https://aifina.internal.flex1.ru/mcp",
      "namespace_prefix": "aifina",
      "max_call_timeout_ms": 10000,
      "pinned_tools": [
        {
          "name": "aifina_get_counterparty_balance",
          "schema_sha256": "dcbb7dbc0f15ff946f34d50959d517db560edb1f2783cd674082d02d7e0421a5",
          "declared_read_only": true,
          "effective_hitl_policy": "auto_read_only_verified"
        },
        {
          "name": "aifina_list_ledger_entries",
          "schema_sha256": "0698787955f04098b6d90c6c8ca5f42d4a871b22dab905fb51877fde5f693f42",
          "declared_read_only": true,
          "effective_hitl_policy": "auto_read_only_verified"
        },
        {
          "name": "aifina_reconcile_invoice_status",
          "schema_sha256": "1a5b03cf062605a79e27305a9849ab549d11d7675c524c00bc748578e4c1aef8",
          "declared_read_only": true,
          "effective_hitl_policy": "auto_read_only_verified"
        },
        {
          "name": "aifina_create_payment_order_draft",
          "schema_sha256": "24a3fea754a329be9336de605daaccfcd116df0a56f3579ecd12fc20e9765523",
          "declared_read_only": false,
          "effective_hitl_policy": "confirm_on_write"
        }
      ]
    }
  }
}
JSON;

    public function __construct(
        private ?string $manifestJsonOverride = null,
        private JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
    ) {}

    /**
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function readManifestJson(): array
    {
        $raw = $this->manifestJsonOverride ?? self::CANONICAL_APP_MANIFEST_JSON;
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
     * hydrated from the inlined `app-manifest.v2.json`.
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
                ownerApp: 'crm',
                qualifiedTable: 'integration.aifina_entity_links',
                displayName: self::ENTITY_DISPLAY_NAMES[$typeKey] ?? $typeKey,
                retentionProfile: new RetentionProfile(
                    defaultLegalBasis: '402fz_art29',
                    supportsLegalHold402Fz: true,
                    minRetentionDays: $retentionDays,
                ),
                supportsBoards: false,
                supportsSavedViews: (bool) ($spec['supports_saved_views'] ?? false),
                requiredAppSlot: self::TARIFF_SLOT,
                extensions: [
                    'discussionProfile' => new DiscussionProfile(enabled: $hasDiscussion),
                    'driveProfile' => new DriveProfile(enabled: $hasDrive),
                ],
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
