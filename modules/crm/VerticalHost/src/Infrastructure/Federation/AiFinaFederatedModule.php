<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\Federation;

use Closure;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\VerticalHost\Domain\Entities\InstalledApp;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppLifecycleState;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\PlacementMatchContext;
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
 * First-party sibling federated module host adapter for `iFina` (`axiomasoft.aifina`, `ADR-N24`, `CF-22`).
 *
 * - Zero direct database connections (`database = null`); all calls traverse `ProxymaSiblingGateway`
 *   (`aifina_mtls_sibling`, `certified_ru_processor_dpa`).
 * - Hydrates permissions, role presets (`aifina.chief_accountant`, `aifina.accountant`, `aifina.finance_auditor`),
 *   federated entities, unified-shell placements (`native_packman_panel` + `declarative_sdui`), and pinned MCP
 *   hashes directly from `manifests/aifina/app-manifest.v2.json` so `VerticalHost/src/` stays 100% vertical-neutral
 *   under `ChassisProductLiteralCheck` without split-string obfuscation.
 * - Enforces 5-contour federated MCP tool visibility, RFC 8785 JCS `schema_sha256` pinning (`403 ai.federated_tool_schema_tampered`),
 *   reverse MCP `sampling` rejection, and 2-phase `at1:` `ConfirmationGate` RFC 8785 JCS argument-hash verification
 *   for ALL non-read-only (`read_only === false`) tools (`draft_awaiting_human_sign`).
 */
final readonly class AiFinaFederatedModule implements FederatedModule
{
    public const string APP_CODE = 'axiomasoft.aifina';
    public const string APP_SLUG = 'aifina';
    public const string TARIFF_SLOT = 'app:accounting';
    public const string TRUST_TIER = 'first_party_sibling';
    public const string DELIVERY_TIER = 'external_app';
    public const string MIN_TARIFF_FEATURE = 'accounting.aifina_federation.enabled';
    public const string OAUTH_AUDIENCE = 'https://aifina.internal.flex1.ru';
    public const string MCP_AUDIENCE = 'https://aifina.internal.flex1.ru/mcp';
    public const string PROXYMA_PROFILE = 'aifina_mtls_sibling';
    public const string PII_POLICY = 'certified_ru_processor_dpa';
    public const string ADAPTER_V1_VERSION = 'v1';
    public const string MANIFEST_SCHEMA_VERSION = '2.0';
    public const string UI_SCHEMA_VERSION = 'aifina.ui/v2';
    public const string TRANSPORT_VERSION = 'v1';

    /** @var list<string> */
    public const array F1_ENABLED_PLACEMENT_CODES = [
        'aifina_main_nav',
        'aifina_deal_postings_tab',
    ];

    /** @var array<string, PlacementSlot> */
    private const array V2_SLOT_MAP = [
        'navigation.sidebar.item' => PlacementSlot::LEFT_NAV_APPS,
        'entity.card.sidebar' => PlacementSlot::ENTITY_TIMELINE_WIDGET,
        'entity.card.tab' => PlacementSlot::ENTITY_CARD_TAB,
        'settings.module.panel' => PlacementSlot::SETTINGS_SECTION,
    ];

    /** @var array<string, PlacementSurfaceMode> */
    private const array V2_RENDER_MODE_MAP = [
        'native_packman_panel' => PlacementSurfaceMode::FEDERATED_SIBLING_SHELL,
        'declarative_sdui' => PlacementSurfaceMode::NATIVE_VUE,
    ];

    private const string V2_PLACEMENT_CODE_PATTERN = '/^[a-z][a-z0-9_]{2,63}$/D';
    private const string PERMISSION_KEY_PATTERN = '/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/D';
    private const string ENTITY_TYPE_PATTERN = '/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/D';
    private const int MAX_SDUI_TIMEOUT_MS = 1500;

    public const array ROLE_PRESET_KEYS = [
        'chief_accountant' => 'aifina.chief_accountant',
        'accountant' => 'aifina.accountant',
        'finance_auditor' => 'aifina.finance_auditor',
    ];

    public const array MUTATING_PERMISSIONS = [
        'aifina.reconciliation.manage',
        'aifina.payments.draft',
        'aifina.settings.manage',
    ];

    public const array PINNED_MCP_TOOL_HASHES = [
        'aifina_get_counterparty_balance' => 'jcs-sha256-v1:dcbb7dbc0f15ff946f34d50959d517db560edb1f2783cd674082d02d7e0421a5',
        'aifina_list_ledger_entries' => 'jcs-sha256-v1:0698787955f04098b6d90c6c8ca5f42d4a871b22dab905fb51877fde5f693f42',
        'aifina_reconcile_invoice_status' => 'jcs-sha256-v1:1a5b03cf062605a79e27305a9849ab549d11d7675c524c00bc748578e4c1aef8',
        'aifina_create_payment_order_draft' => 'jcs-sha256-v1:24a3fea754a329be9336de605daaccfcd116df0a56f3579ecd12fc20e9765523',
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

    /**
     * @param ?Closure(string, string, string, PlacementMatchContext): bool $confirmationGateVerifier
     *        `(string $approvalTicket, string $toolName, string $expectedPayloadJcsSha256, PlacementMatchContext $ctx): bool`
     */
    public function __construct(
        private ?string $manifestJsonPath = null,
        private JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
        private ?Closure $confirmationGateVerifier = null,
    ) {}

    #[\NoDiscard]
    public function manifestPath(): string
    {
        return $this->manifestJsonPath ?? dirname(__DIR__, 3).'/manifests/aifina/app-manifest.v2.json';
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
     * Validates the v1 adapter compatibility tuple against server-issued / pinned versions.
     *
     * @throws DomainProblem when any version does not match the frozen v1/v2 contract
     */
    public function assertAdapterV1Versions(
        string $manifestSchemaVersion,
        string $adapterVersion = self::ADAPTER_V1_VERSION,
        string $uiSchemaVersion = self::UI_SCHEMA_VERSION,
        string $transportVersion = self::TRANSPORT_VERSION,
    ): void {
        $mismatchedKeys = [];
        if ($manifestSchemaVersion !== self::MANIFEST_SCHEMA_VERSION) {
            $mismatchedKeys[] = 'manifest_schema_version';
        }
        if ($adapterVersion !== self::ADAPTER_V1_VERSION) {
            $mismatchedKeys[] = 'adapter_version';
        }
        if ($uiSchemaVersion !== self::UI_SCHEMA_VERSION) {
            $mismatchedKeys[] = 'ui_schema_version';
        }
        if ($transportVersion !== self::TRANSPORT_VERSION) {
            $mismatchedKeys[] = 'transport_version';
        }

        if ($mismatchedKeys !== []) {
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'vertical_host.aifina_adapter_version_unsupported',
                detail: 'Incompatible iFina adapter v1/v2 version tuple; entry is closed until a compatible pair is restored.',
                context: [
                    'mismatched_keys' => $mismatchedKeys,
                    'fallback' => 'standalone_entry_without_ticket',
                ],
                httpStatusOverride: 409,
            );
        }
    }

    /**
     * @return list<AppPlacementDescriptor>
     */
    public function placements(): array
    {
        $manifest = $this->readManifestJson();
        $schemaVersion = isset($manifest['manifest_schema_version']) && is_string($manifest['manifest_schema_version'])
            ? $manifest['manifest_schema_version']
            : '';
        $this->assertAdapterV1Versions($schemaVersion);

        $placementRows = $manifest['placements'] ?? null;
        if (! is_array($placementRows) || ! array_is_list($placementRows)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'vertical_host.aifina_placement_invalid',
                detail: 'iFina manifest placements must be a list of placement descriptors.',
                httpStatusOverride: 422,
            );
        }

        $out = [];
        $seenCodes = [];

        foreach ($placementRows as $index => $spec) {
            $adapted = $this->adaptPlacementSpec($spec, $index);
            $code = $adapted['descriptor']->placementId;
            if (isset($seenCodes[$code])) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'vertical_host.aifina_placement_invalid',
                    detail: sprintf('Duplicate iFina placement_code "%s".', $code),
                    context: ['placement_code' => $code, 'index' => $index],
                    httpStatusOverride: 422,
                );
            }
            $seenCodes[$code] = true;
            $out[] = $adapted['descriptor'];
        }

        return $out;
    }

    /**
     * Applies the strict v1 adapter to the installed snapshot and filters descriptors for the current
     * installation, active company, per-placement toggle, C14 personal seat/feature/capability, and F1 profile.
     *
     * Incompatible rows or version mismatches fail closed (omitting only iFina entries so sibling CRM sections keep working).
     *
     * @param list<string> $enabledPlacementCodes
     * @param list<string> $enabledCompanyIds Optional allowlist of active company IDs (empty = all companies in account)
     * @param array<string, list<string>> $disabledPlacementsByCompany Map `<company_id> => list<placement_code>`
     * @return list<AppPlacementDescriptor>
     */
    #[\NoDiscard]
    public function resolveInstalledPlacements(
        InstalledApp $app,
        PlacementMatchContext $ctx,
        bool $f1ReadOnlyProfile = true,
        string $adapterVersion = self::ADAPTER_V1_VERSION,
        string $uiSchemaVersion = self::UI_SCHEMA_VERSION,
        string $transportVersion = self::TRANSPORT_VERSION,
        array $enabledPlacementCodes = self::F1_ENABLED_PLACEMENT_CODES,
        array $enabledCompanyIds = [],
        array $disabledPlacementsByCompany = [],
    ): array {
        if ($app->accountId !== $ctx->accountId
            || $app->appCode->value !== self::APP_CODE
            || $app->slug !== self::APP_SLUG
            || ! $app->lifecycleState->allowsRead()) {
            return [];
        }

        $manifest = $app->manifestSnapshot;
        $schemaVersion = isset($manifest['manifest_schema_version']) && is_string($manifest['manifest_schema_version'])
            ? $manifest['manifest_schema_version']
            : '';

        try {
            $this->assertAdapterV1Versions(
                manifestSchemaVersion: $schemaVersion,
                adapterVersion: $adapterVersion,
                uiSchemaVersion: $uiSchemaVersion,
                transportVersion: $transportVersion,
            );
        } catch (DomainProblem) {
            return [];
        }

        if ($enabledCompanyIds !== [] && ! in_array($ctx->activeCompanyId, $enabledCompanyIds, true)) {
            return [];
        }

        if (! in_array($app->tariffSlot, $ctx->entitledTariffSlots, true)) {
            return [];
        }

        // C14: mandatory personal seat, strictly zero account-owner bypass.
        if (! in_array($app->tariffSlot, $ctx->assignedAppSlots, true)) {
            return [];
        }

        $placementRows = $manifest['placements'] ?? null;
        if (! is_array($placementRows) || ! array_is_list($placementRows)) {
            return [];
        }

        $allowedPlacementSet = $f1ReadOnlyProfile
            ? array_values(array_intersect($enabledPlacementCodes, self::F1_ENABLED_PLACEMENT_CODES))
            : $enabledPlacementCodes;
        $disabledForCompany = $disabledPlacementsByCompany[$ctx->activeCompanyId] ?? [];
        $targetEntityType = $ctx->entityTypeKey();
        $filterBySlot = $ctx->slot !== '' && $ctx->slot !== '*';

        $matched = [];
        $seenCodes = [];

        foreach ($placementRows as $index => $spec) {
            try {
                $adapted = $this->adaptPlacementSpec($spec, $index);
            } catch (DomainProblem) {
                continue;
            }

            $descriptor = $adapted['descriptor'];
            $code = $descriptor->placementId;

            if (isset($seenCodes[$code])) {
                continue;
            }
            $seenCodes[$code] = true;

            if (! in_array($code, $allowedPlacementSet, true)) {
                continue;
            }

            if (in_array($code, $disabledForCompany, true)) {
                continue;
            }

            if (! in_array($adapted['min_tariff_feature'], $ctx->entitledFeatures, true)) {
                continue;
            }

            if ($descriptor->requiredPermission === null || ! in_array($descriptor->requiredPermission, $ctx->activeCapabilities, true)) {
                continue;
            }

            if ($filterBySlot && $ctx->slot !== $adapted['v2_slot'] && $ctx->slot !== $descriptor->slot->value) {
                continue;
            }

            if ($descriptor->slot->isEntityScoped() && $targetEntityType !== null) {
                if (! in_array($targetEntityType, $descriptor->targetEntityTypes, true)) {
                    continue;
                }
            } elseif ($descriptor->slot->isEntityScoped() && $ctx->entityRef !== null) {
                continue;
            }

            $matched[] = $descriptor;
        }

        usort(
            $matched,
            static fn (AppPlacementDescriptor $a, AppPlacementDescriptor $b): int => [$a->sortOrder, $a->placementId] <=> [$b->sortOrder, $b->placementId],
        );

        return $matched;
    }

    /**
     * @return array{descriptor: AppPlacementDescriptor, v2_slot: string, min_tariff_feature: string}
     */
    private function adaptPlacementSpec(mixed $spec, int $index): array
    {
        if (! is_array($spec)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'vertical_host.aifina_placement_invalid',
                detail: sprintf('iFina placement at index %d must be an object.', $index),
                context: ['index' => $index],
                httpStatusOverride: 422,
            );
        }

        $placementCode = $spec['placement_code'] ?? null;
        if (! is_string($placementCode) || preg_match(self::V2_PLACEMENT_CODE_PATTERN, $placementCode) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'vertical_host.aifina_placement_invalid',
                detail: 'Missing or invalid iFina placement_code (expected snake_case without dots).',
                context: ['index' => $index, 'placement_code' => is_scalar($placementCode) ? (string) $placementCode : gettype($placementCode)],
                httpStatusOverride: 422,
            );
        }

        $v2Slot = $spec['slot'] ?? null;
        if (! is_string($v2Slot) || ! array_key_exists($v2Slot, self::V2_SLOT_MAP)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'vertical_host.aifina_placement_invalid',
                detail: sprintf('Unknown or missing slot for iFina placement "%s".', $placementCode),
                context: ['placement_code' => $placementCode, 'slot' => is_scalar($v2Slot) ? (string) $v2Slot : gettype($v2Slot)],
                httpStatusOverride: 422,
            );
        }
        $slot = self::V2_SLOT_MAP[$v2Slot];

        $renderMode = $spec['render_mode'] ?? null;
        if (! is_string($renderMode) || ! array_key_exists($renderMode, self::V2_RENDER_MODE_MAP)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'vertical_host.aifina_placement_invalid',
                detail: sprintf('Unsupported or missing render_mode for iFina placement "%s".', $placementCode),
                context: ['placement_code' => $placementCode, 'render_mode' => is_scalar($renderMode) ? (string) $renderMode : gettype($renderMode)],
                httpStatusOverride: 422,
            );
        }
        $surfaceMode = self::V2_RENDER_MODE_MAP[$renderMode];

        $i18nTitleKey = $spec['i18n_title_key'] ?? null;
        if (! is_string($i18nTitleKey) || trim($i18nTitleKey) === '') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'vertical_host.aifina_placement_invalid',
                detail: sprintf('Missing required i18n_title_key for iFina placement "%s".', $placementCode),
                context: ['placement_code' => $placementCode],
                httpStatusOverride: 422,
            );
        }

        $accessGate = $spec['access_gate'] ?? null;
        if (! is_array($accessGate)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'vertical_host.aifina_placement_invalid',
                detail: sprintf('Missing required access_gate for iFina placement "%s".', $placementCode),
                context: ['placement_code' => $placementCode],
                httpStatusOverride: 422,
            );
        }

        if (($accessGate['require_app_seat'] ?? null) !== true) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'vertical_host.aifina_placement_invalid',
                detail: sprintf('iFina placement "%s" must require a personal app seat (C14).', $placementCode),
                context: ['placement_code' => $placementCode],
                httpStatusOverride: 422,
            );
        }

        $minTariffFeature = $accessGate['min_tariff_feature'] ?? null;
        if (! is_string($minTariffFeature) || trim($minTariffFeature) === '') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'vertical_host.aifina_placement_invalid',
                detail: sprintf('Missing required min_tariff_feature for iFina placement "%s".', $placementCode),
                context: ['placement_code' => $placementCode],
                httpStatusOverride: 422,
            );
        }

        $requiredCaps = $accessGate['required_capabilities'] ?? null;
        if (! is_array($requiredCaps)
            || ! array_is_list($requiredCaps)
            || count($requiredCaps) !== 1
            || ! is_string($requiredCaps[0])
            || preg_match(self::PERMISSION_KEY_PATTERN, $requiredCaps[0]) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'vertical_host.aifina_placement_invalid',
                detail: sprintf('iFina placement "%s" must declare exactly one valid required_capability.', $placementCode),
                context: [
                    'placement_code' => $placementCode,
                    'capability_count' => is_array($requiredCaps) ? count($requiredCaps) : 0,
                ],
                httpStatusOverride: 422,
            );
        }
        $requiredPermission = $requiredCaps[0];

        $rawTargetEntities = is_array($spec['target_filter'] ?? null) ? ($spec['target_filter']['entity_types'] ?? null) : null;
        $targetEntityTypes = [];
        if ($rawTargetEntities !== null) {
            if (! is_array($rawTargetEntities) || ! array_is_list($rawTargetEntities)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'vertical_host.aifina_placement_invalid',
                    detail: sprintf('Invalid target_filter.entity_types for iFina placement "%s".', $placementCode),
                    context: ['placement_code' => $placementCode],
                    httpStatusOverride: 422,
                );
            }
            foreach ($rawTargetEntities as $entityType) {
                if (! is_string($entityType) || preg_match(self::ENTITY_TYPE_PATTERN, $entityType) !== 1) {
                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'vertical_host.aifina_placement_invalid',
                        detail: sprintf('Invalid entity type in target_filter for iFina placement "%s".', $placementCode),
                        context: ['placement_code' => $placementCode],
                        httpStatusOverride: 422,
                    );
                }
                $targetEntityTypes[] = $entityType;
            }
        }

        if ($slot->isEntityScoped() && $targetEntityTypes === []) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'vertical_host.aifina_placement_invalid',
                detail: sprintf('Entity-scoped iFina placement "%s" must declare target_filter.entity_types.', $placementCode),
                context: ['placement_code' => $placementCode],
                httpStatusOverride: 422,
            );
        }
        if (! $slot->isEntityScoped() && $targetEntityTypes !== []) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'vertical_host.aifina_placement_invalid',
                detail: sprintf('Global iFina placement "%s" must not declare target_filter.entity_types.', $placementCode),
                context: ['placement_code' => $placementCode],
                httpStatusOverride: 422,
            );
        }

        if ($renderMode === 'declarative_sdui') {
            $sduiSource = $spec['sdui_source'] ?? null;
            $endpointPath = is_array($sduiSource) ? ($sduiSource['endpoint_path'] ?? null) : null;
            if (! is_string($endpointPath) || ! str_starts_with($endpointPath, '/') || str_starts_with($endpointPath, '//')) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'vertical_host.aifina_placement_invalid',
                    detail: sprintf('Invalid sdui_source.endpoint_path for declarative_sdui placement "%s".', $placementCode),
                    context: ['placement_code' => $placementCode],
                    httpStatusOverride: 422,
                );
            }
            if (array_key_exists('timeout_ms', $sduiSource)) {
                $timeoutMs = $sduiSource['timeout_ms'];
                if (! is_int($timeoutMs) || $timeoutMs < 1 || $timeoutMs > self::MAX_SDUI_TIMEOUT_MS) {
                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'vertical_host.aifina_placement_invalid',
                        detail: sprintf('sdui_source.timeout_ms for "%s" must be between 1 and %d ms.', $placementCode, self::MAX_SDUI_TIMEOUT_MS),
                        context: ['placement_code' => $placementCode],
                        httpStatusOverride: 422,
                    );
                }
            }
            $entrypoint = $endpointPath;
        } else {
            $entrypoint = 'mfe://aifina/'.$placementCode;
        }

        $descriptor = new AppPlacementDescriptor(
            placementId: $placementCode,
            appSlug: self::APP_SLUG,
            slot: $slot,
            surfaceMode: $surfaceMode,
            title: $i18nTitleKey,
            entrypoint: $entrypoint,
            requiredAppSlot: self::TARIFF_SLOT,
            requiredPermission: $requiredPermission,
            targetEntityTypes: $targetEntityTypes,
            sortOrder: (int) ($spec['priority'] ?? 100),
        );

        return [
            'descriptor' => $descriptor,
            'v2_slot' => $v2Slot,
            'min_tariff_feature' => $minTariffFeature,
        ];
    }

    /**
     * @return array<string, string>
     */
    public function pinnedMcpTools(): array
    {
        $manifest = $this->readManifestJson();
        $pinnedMap = $this->extractPinnedHashesFromSnapshot($manifest);
        if ($pinnedMap === []) {
            return self::PINNED_MCP_TOOL_HASHES;
        }

        $prefixed = [];
        foreach ($pinnedMap as $name => $sha) {
            $prefixed[$name] = str_starts_with($sha, 'jcs-sha256-v1:') ? $sha : 'jcs-sha256-v1:'.$sha;
        }

        return $prefixed;
    }

    /**
     * Canonical tool descriptor definitions (`{name, description, inputSchema}`) pinned by RFC 8785 JCS SHA-256.
     *
     * @return array<string, array{name: string, description: string, inputSchema: array<string, mixed>}>
     */
    #[\NoDiscard]
    public static function canonicalToolDescriptors(): array
    {
        return [
            'aifina_get_counterparty_balance' => [
                'name' => 'aifina_get_counterparty_balance',
                'description' => 'Read counterparty receivable (62) and payable (60) balances and open invoices from iFina.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['counterparty_company_ref'],
                    'properties' => [
                        'counterparty_company_ref' => ['type' => 'string', 'pattern' => '^sales\\.company:[0-9a-f-]{36}$'],
                        'as_of_date' => ['type' => 'string', 'format' => 'date'],
                    ],
                ],
            ],
            'aifina_list_ledger_entries' => [
                'name' => 'aifina_list_ledger_entries',
                'description' => 'List general ledger posting entries in iFina filtered by period, entity reference, and account code.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['period_start', 'period_end'],
                    'properties' => [
                        'period_start' => ['type' => 'string', 'format' => 'date'],
                        'period_end' => ['type' => 'string', 'format' => 'date'],
                        'local_entity_ref' => ['type' => 'string'],
                        'account_code' => ['type' => 'string'],
                        'cursor' => ['type' => 'string'],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
                    ],
                ],
            ],
            'aifina_reconcile_invoice_status' => [
                'name' => 'aifina_reconcile_invoice_status',
                'description' => 'Compare CRM primary document totals with iFina general ledger postings and payment status.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['entity_ref'],
                    'properties' => [
                        'entity_ref' => ['type' => 'string'],
                    ],
                ],
            ],
            'aifina_create_payment_order_draft' => [
                'name' => 'aifina_create_payment_order_draft',
                'description' => 'Create an unsigned draft payment order in iFina awaiting human accountant signature.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['idempotency_key', 'counterparty_company_ref', 'amount_minor', 'vat_rate_code', 'payment_purpose', 'due_date'],
                    'properties' => [
                        'idempotency_key' => ['type' => 'string', 'minLength' => 8, 'maxLength' => 128],
                        'counterparty_company_ref' => ['type' => 'string', 'pattern' => '^sales\\.company:[0-9a-f-]{36}$'],
                        'source_entity_ref' => ['type' => 'string'],
                        'amount_minor' => ['type' => 'integer', 'minimum' => 1],
                        'vat_rate_code' => ['type' => 'string'],
                        'payment_purpose' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 210],
                        'due_date' => ['type' => 'string', 'format' => 'date'],
                    ],
                ],
            ],
        ];
    }

    /**
     * Computes the canonical RFC 8785 JCS SHA-256 hash of `($toolName, $arguments)` bound into `at1:` approval tickets (`S02`).
     *
     * @param array<string, mixed> $arguments
     */
    #[\NoDiscard]
    public function computeApprovalPayloadJcsSha256(string $toolName, array $arguments): string
    {
        $canonical = $this->canonicalizer->canonicalizeValue([
            'tool_name' => $toolName,
            'arguments' => $arguments,
        ], true);

        return hash('sha256', $canonical);
    }

    /**
     * Resolves visible `aifina_*` MCP tool names for `tools/list` under the 5-contour gate:
     * (1) `mod.installed_apps(slug='aifina').lifecycle_state IN ('active', 'grace_over_quota')`;
     * (2) `accounting.aifina_federation.enabled` + `app:accounting` in EntitlementSnapshot v2;
     * (3) personal `AppSeat` `app:accounting` (strictly zero owner bypass);
     * (4) active role possesses required `aifina.*` capability (and write tools stripped in `grace_over_quota`);
     * (5) live tool descriptor matches RFC 8785 JCS `schema_sha256` pinned in `manifest_snapshot`.
     *
     * @param ?array<string, array{name: string, description: string, inputSchema: array<string, mixed>}> $liveRemoteDescriptors
     * @param ?Closure(string, array<string, mixed>): void $auditLogger
     * @return list<string>
     */
    #[\NoDiscard]
    public function resolveVisibleMcpTools(
        InstalledApp $app,
        PlacementMatchContext $ctx,
        ?array $liveRemoteDescriptors = null,
        ?Closure $auditLogger = null,
    ): array {
        if ($app->slug !== self::APP_SLUG) {
            return [];
        }

        if (
            $app->lifecycleState !== AppLifecycleState::Active
            && $app->lifecycleState !== AppLifecycleState::GraceOverQuota
        ) {
            return [];
        }

        if (
            ! in_array(self::TARIFF_SLOT, $ctx->entitledTariffSlots, true)
            || ! in_array(self::MIN_TARIFF_FEATURE, $ctx->entitledFeatures, true)
        ) {
            return [];
        }

        if (! in_array(self::TARIFF_SLOT, $ctx->assignedAppSlots, true)) {
            return [];
        }

        $manifest = $app->manifestSnapshot;
        $declaredTools = $manifest['operations']['mcp_tools'] ?? [];
        if (! is_array($declaredTools)) {
            return [];
        }

        $pinnedEntries = $this->extractPinnedToolEntriesFromSnapshot($manifest);
        $descriptors = $liveRemoteDescriptors ?? self::canonicalToolDescriptors();
        $isReadOnlyGrace = $app->lifecycleState === AppLifecycleState::GraceOverQuota;

        $visible = [];
        foreach ($declaredTools as $toolSpec) {
            if (! is_array($toolSpec)) {
                continue;
            }
            $toolName = (string) ($toolSpec['name'] ?? '');
            $requiredPerm = (string) ($toolSpec['required_permission'] ?? '');

            if ($toolName === '' || $requiredPerm === '' || ! isset($pinnedEntries[$toolName])) {
                continue;
            }

            $pinnedEntry = $pinnedEntries[$toolName];
            $isReadOnly = $this->isToolReadOnly($toolSpec, $pinnedEntry);

            if ($isReadOnlyGrace && ! $isReadOnly) {
                continue;
            }

            if (! in_array($requiredPerm, $ctx->activeCapabilities, true)) {
                continue;
            }

            if (! isset($descriptors[$toolName])) {
                continue;
            }

            $this->assertPinnedToolSchemaMatches(
                toolName: $toolName,
                remoteDescriptor: $descriptors[$toolName],
                expectedSha256Hex: $pinnedEntry['schema_sha256'],
                auditLogger: $auditLogger,
            );

            $visible[] = $toolName;
        }

        return $visible;
    }

    /**
     * Verifies RFC 8785 JCS `schema_sha256` against Tool Poisoning / Rug-Pull (`403 ai.federated_tool_schema_tampered`).
     *
     * @param array{name: string, description: string, inputSchema: array<string, mixed>} $remoteDescriptor
     * @param ?Closure(string, array<string, mixed>): void $auditLogger
     */
    public function assertPinnedToolSchemaMatches(
        string $toolName,
        array $remoteDescriptor,
        string $expectedSha256Hex,
        ?Closure $auditLogger = null,
    ): void {
        $normalizedExpected = str_starts_with($expectedSha256Hex, 'jcs-sha256-v1:')
            ? substr($expectedSha256Hex, strlen('jcs-sha256-v1:'))
            : $expectedSha256Hex;

        $canonicalJson = $this->canonicalizer->canonicalizeValue([
            'name' => $remoteDescriptor['name'],
            'description' => $remoteDescriptor['description'],
            'inputSchema' => $remoteDescriptor['inputSchema'],
        ], true);
        $actualSha256 = hash('sha256', $canonicalJson);

        if (! hash_equals($normalizedExpected, $actualSha256)) {
            if ($auditLogger !== null) {
                ($auditLogger)('ai.federated_tool_schema_tampered', [
                    'app_slug' => self::APP_SLUG,
                    'tool_name' => $toolName,
                    'expected_sha256' => $normalizedExpected,
                    'actual_sha256' => $actualSha256,
                ]);
            }

            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'ai.federated_tool_schema_tampered',
                detail: sprintf(
                    'Federated MCP tool "%s" failed RFC 8785 JCS schema_sha256 pinning verification.',
                    $toolName,
                ),
                context: [
                    'tool_name' => $toolName,
                    'expected_sha256' => $normalizedExpected,
                    'actual_sha256' => $actualSha256,
                ],
                httpStatusOverride: 403,
            );
        }
    }

    /**
     * Enforces 5-contour seat/capability/pinning checks, distinct unpinned-tool errors, and 2-phase
     * `ConfirmationGate` (`at1:`) RFC 8785 JCS argument-hash verification for ALL non-read-only `aifina_*` tools.
     *
     * @param array<string, mixed> $arguments
     * @param array{name: string, description: string, inputSchema: array<string, mixed>} $remoteDescriptor
     * @param ?Closure(string, array<string, mixed>): void $auditLogger
     */
    #[\NoDiscard]
    public function authorizeFederatedToolInvocation(
        InstalledApp $app,
        PlacementMatchContext $ctx,
        string $toolName,
        array $arguments,
        array $remoteDescriptor,
        ?string $approvalTicket = null,
        bool $approverHasPersonalAppSeat = false,
        ?Closure $auditLogger = null,
    ): string {
        if (
            $app->slug !== self::APP_SLUG
            || ($app->lifecycleState !== AppLifecycleState::Active && $app->lifecycleState !== AppLifecycleState::GraceOverQuota)
        ) {
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'vertical_host.app_not_active',
                detail: sprintf('Federated sibling app "%s" is not in an active/readable lifecycle state.', $app->slug),
                context: ['tool_name' => $toolName, 'lifecycle_state' => $app->lifecycleState->value],
                httpStatusOverride: 409,
            );
        }

        if (
            ! in_array(self::TARIFF_SLOT, $ctx->entitledTariffSlots, true)
            || ! in_array(self::MIN_TARIFF_FEATURE, $ctx->entitledFeatures, true)
        ) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.tariff_slot_required',
                detail: sprintf('Account lacks active "%s" tariff slot or "%s" feature.', self::TARIFF_SLOT, self::MIN_TARIFF_FEATURE),
                context: ['tool_name' => $toolName],
                httpStatusOverride: 403,
            );
        }

        if (! in_array(self::TARIFF_SLOT, $ctx->assignedAppSlots, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.app_seat_required',
                detail: sprintf('Personal AppSeat "%s" is required to invoke federated MCP tool "%s".', self::TARIFF_SLOT, $toolName),
                context: ['tool_name' => $toolName],
                httpStatusOverride: 403,
            );
        }

        $manifest = $app->manifestSnapshot;
        $toolSpec = $this->findDeclaredToolSpec($manifest, $toolName);
        $pinnedEntries = $this->extractPinnedToolEntriesFromSnapshot($manifest);
        $pinnedEntry = $pinnedEntries[$toolName] ?? null;

        if ($toolSpec === null || $pinnedEntry === null) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'ai.federated_tool_unpinned',
                detail: sprintf('Federated MCP tool "%s" is unknown or not pinned in the installed app manifest.', $toolName),
                context: ['tool_name' => $toolName, 'app_slug' => self::APP_SLUG],
                httpStatusOverride: 403,
            );
        }

        $isReadOnly = $this->isToolReadOnly($toolSpec, $pinnedEntry);

        if ($app->lifecycleState === AppLifecycleState::GraceOverQuota && ! $isReadOnly) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.grace_read_only_mode',
                detail: sprintf('Mutating federated MCP tool "%s" is disabled during read-only grace over quota.', $toolName),
                context: ['tool_name' => $toolName],
                httpStatusOverride: 403,
            );
        }

        $requiredPerm = (string) ($toolSpec['required_permission'] ?? '');
        if ($requiredPerm === '' || ! in_array($requiredPerm, $ctx->activeCapabilities, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'access.missing_sibling_capability',
                detail: sprintf('Active role lacks capability "%s" required to invoke "%s".', $requiredPerm, $toolName),
                context: ['tool_name' => $toolName, 'required_permission' => $requiredPerm],
                httpStatusOverride: 403,
            );
        }

        $this->assertPinnedToolSchemaMatches(
            toolName: $toolName,
            remoteDescriptor: $remoteDescriptor,
            expectedSha256Hex: $pinnedEntry['schema_sha256'],
            auditLogger: $auditLogger,
        );

        // Gate ALL non-read-only (`read_only === false`) tools with 2-phase ConfirmationGate (`at1:` + JCS hash)!
        if (! $isReadOnly) {
            if ($approvalTicket === null || ! str_starts_with($approvalTicket, 'at1:')) {
                throw new DomainProblem(
                    category: ProblemCategory::PreconditionFailed,
                    errorCode: 'ai.confirmation_gate_required',
                    detail: sprintf('Mutating federated tool "%s" requires a verified 2-phase at1: ConfirmationGate ticket.', $toolName),
                    context: ['tool_name' => $toolName],
                    httpStatusOverride: 403,
                );
            }

            if ($this->confirmationGateVerifier === null) {
                throw new DomainProblem(
                    category: ProblemCategory::Internal,
                    errorCode: 'ai.confirmation_gate_unconfigured',
                    detail: 'ConfirmationGate verifier must be configured to validate at1: tickets (fail closed).',
                    context: ['tool_name' => $toolName],
                    httpStatusOverride: 403,
                );
            }

            $expectedJcsSha256 = $this->computeApprovalPayloadJcsSha256($toolName, $arguments);
            $verifiedTicket = ($this->confirmationGateVerifier)($approvalTicket, $toolName, $expectedJcsSha256, $ctx);
            if (! $verifiedTicket) {
                throw new DomainProblem(
                    category: ProblemCategory::PreconditionFailed,
                    errorCode: 'ai.confirmation_gate_ticket_mismatch',
                    detail: sprintf('ConfirmationGate ticket failed RFC 8785 JCS argument-hash verification for "%s".', $toolName),
                    context: ['tool_name' => $toolName, 'expected_payload_jcs_sha256' => $expectedJcsSha256],
                    httpStatusOverride: 403,
                );
            }

            if (! $approverHasPersonalAppSeat) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'entitlements.approver_app_seat_required',
                    detail: sprintf('HITL approver for mutating tool "%s" must hold a personal %s seat.', $toolName, self::TARIFF_SLOT),
                    context: ['tool_name' => $toolName],
                    httpStatusOverride: 403,
                );
            }

            if (($arguments['auto_sign'] ?? false) === true || ($arguments['auto_submit'] ?? false) === true) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'ai.payment_execution_forbidden',
                    detail: 'AI agents may only create accounting drafts (draft_awaiting_human_sign) and never sign or submit final postings/payments.',
                    context: ['tool_name' => $toolName],
                    httpStatusOverride: 422,
                );
            }

            return 'draft_awaiting_human_sign';
        }

        return 'auto_read_only_verified';
    }

    public function rejectInboundMcpMethod(string $jsonRpcMethod): void
    {
        if (str_starts_with($jsonRpcMethod, 'sampling/')) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'ai.federated_reverse_sampling_forbidden',
                detail: sprintf('Inbound reverse MCP method "%s" from federated app "%s" is strictly forbidden.', $jsonRpcMethod, self::APP_SLUG),
                context: ['method' => $jsonRpcMethod, 'app_slug' => self::APP_SLUG],
                httpStatusOverride: 403,
            );
        }
    }

    /**
     * @param array<string, mixed> $toolSpec
     * @param array{schema_sha256: string, declared_read_only: bool, effective_hitl_policy: string} $pinnedEntry
     */
    private function isToolReadOnly(array $toolSpec, array $pinnedEntry): bool
    {
        return ((bool) ($toolSpec['read_only'] ?? false)) === true
            && $pinnedEntry['declared_read_only'] === true
            && $pinnedEntry['effective_hitl_policy'] === 'auto_read_only_verified';
    }

    /**
     * @param array<string, mixed> $manifest
     * @return ?array<string, mixed>
     */
    private function findDeclaredToolSpec(array $manifest, string $toolName): ?array
    {
        $declaredTools = $manifest['operations']['mcp_tools'] ?? [];
        if (! is_array($declaredTools)) {
            return null;
        }

        foreach ($declaredTools as $spec) {
            if (is_array($spec) && (string) ($spec['name'] ?? '') === $toolName) {
                return $spec;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $manifest
     * @return array<string, string>
     */
    private function extractPinnedHashesFromSnapshot(array $manifest): array
    {
        $entries = $this->extractPinnedToolEntriesFromSnapshot($manifest);
        $map = [];
        foreach ($entries as $name => $entry) {
            $map[$name] = $entry['schema_sha256'];
        }

        return $map;
    }

    /**
     * @param array<string, mixed> $manifest
     * @return array<string, array{schema_sha256: string, declared_read_only: bool, effective_hitl_policy: string}>
     */
    private function extractPinnedToolEntriesFromSnapshot(array $manifest): array
    {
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
                $map[$name] = [
                    'schema_sha256' => $sha,
                    'declared_read_only' => (bool) ($entry['declared_read_only'] ?? false),
                    'effective_hitl_policy' => (string) ($entry['effective_hitl_policy'] ?? 'confirm_on_write'),
                ];
            }
        }

        return $map;
    }
}
