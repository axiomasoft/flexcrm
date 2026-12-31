<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\Federation;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Kernel\Json\JcsCanonicalizer;
use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCMS\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\VerticalHost\Domain\Entities\InstalledApp;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppLifecycleState;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\PlacementMatchContext;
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
    public const string RECONCILIATION_PLACEMENT_CODE = 'aifina_company_reconciliation_tab';
    public const string RECONCILIATION_REQUIRED_CAPABILITY = 'aifina.reconciliation.read';
    public const string RECONCILIATION_CONTRACT_VERSION = 'reconciliation.comparison.v1';
    public const string RECONCILIATION_READ_PATH = '/federated/v1/reconciliation/compare';
    public const string RECONCILIATION_ENTITY_TYPE = 'sales.company';
    public const string RECONCILIATION_BOOK_CODE = 'RSBU';
    public const string RECONCILIATION_SIGN_RULE = 'OUR_MINUS_COUNTERPARTY';
    public const string RECONCILIATION_ROLLBACK_TO = 'reports.reconciliation.v1';
    public const string RECONCILIATION_NO_COUNTERPARTY_MESSAGE = 'Нет данных для сравнения';
    public const string CONNECTION_STATUS_PLACEMENT_CODE = 'aifina_settings_panel';
    public const string CONNECTION_STATUS_REQUIRED_CAPABILITY = 'aifina.settings.manage';
    public const string CONNECTION_STATUS_CONTRACT_VERSION = 'connection.status.v1';
    public const string CONNECTION_STATUS_READ_PATH = '/federated/v1/connection/status';
    public const string CONNECTION_STATUS_SLOT = 'settings.module.panel';
    public const string CONNECTION_STATUS_RETURN_PARENT = '/settings';
    public const string CONNECTION_STATUS_ALLOWED_ACTION = 'check_connection';
    public const int CONNECTION_STATUS_DEFAULT_MAX_API_AGE_SECONDS = 300;

    /** @var list<string> Sync intent states from `integration.aifina_sync_intents` treated as unfinished. */
    private const array UNFINISHED_INTENT_STATES = [
        'pending',
        'in_flight',
        'uncertain',
        'delivered_awaiting_posting',
        'discrepancy_flagged',
        'dead_letter',
    ];

    /** @var list<string> Intent states whose remote `o4` outcome is not yet confirmed. */
    private const array UNKNOWN_O4_INTENT_STATES = [
        'pending',
        'in_flight',
        'uncertain',
    ];

    /** @var list<string> Keys forbidden in upstream connection status / diagnostic payloads (case-insensitive). */
    public const array FORBIDDEN_SECRET_KEYS = [
        'token',
        'access_token',
        'refresh_token',
        'launch_token',
        'id_token',
        'secret',
        'client_secret',
        'webhook_secret',
        'password',
        'api_key',
        'apikey',
        'authorization',
        'grant_bearer',
        'bearer',
        'cookie',
        'set-cookie',
        'dsn',
        'private_key',
        'privatekey',
        'session_id',
        'idempotency_key',
        'payload_jcs',
        'inn',
        'kpp',
        'ogrn',
        'iban',
        'bik',
        'account_number',
        'accountnumber',
    ];

    /**
     * Canonical mapping from upstream `aifina` warning codes (`connection.status.v1`)
     * to FlexCRM warning codes (`DEV-C74-01`).
     *
     * @var array<string, string>
     */
    public const array UPSTREAM_WARNING_ALIASES = [
        'unfinished_intent_o4_unknown' => 'unknown_o4_outcome',
        'unfinished_intent_present' => 'unfinished_sync_intent',
    ];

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
    private const string UUIDV7_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D';
    private const string ISO_DATE_PATTERN = '/^\d{4}-\d{2}-\d{2}$/D';
    private const string CURRENCY_CODE_PATTERN = '/^[A-Z]{3}$/D';
    private const string INTEGER_MINOR_PATTERN = '/^-?(?:0|[1-9][0-9]*)$/D';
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

    /**
     * Canonical read-only registration descriptor for `aifina_company_reconciliation_tab` (`C67c`, `Z307`, `Z311`).
     * Strictly requires `aifina.reconciliation.read`, personal `app:accounting` seat, `sales.company` target,
     * and forbids falling back to any other placement or entity link type.
     *
     * @return array{
     *   placement_code: string,
     *   contract_version: string,
     *   method: 'GET',
     *   path: string,
     *   slot: string,
     *   target_entity_type: string,
     *   required_capability: string,
     *   required_app_seat: bool,
     *   min_tariff_feature: string,
     *   book_code: string,
     *   sign_rule: string,
     *   read_only: bool,
     *   fallback_allowed: bool,
     *   rollback_supported_to: string
     * }
     */
    #[\NoDiscard]
    public static function reconciliationComparisonReadSpec(): array
    {
        return [
            'placement_code' => self::RECONCILIATION_PLACEMENT_CODE,
            'contract_version' => self::RECONCILIATION_CONTRACT_VERSION,
            'method' => 'GET',
            'path' => self::RECONCILIATION_READ_PATH,
            'slot' => 'entity.card.tab',
            'target_entity_type' => self::RECONCILIATION_ENTITY_TYPE,
            'required_capability' => self::RECONCILIATION_REQUIRED_CAPABILITY,
            'required_app_seat' => true,
            'min_tariff_feature' => self::MIN_TARIFF_FEATURE,
            'book_code' => self::RECONCILIATION_BOOK_CODE,
            'sign_rule' => self::RECONCILIATION_SIGN_RULE,
            'read_only' => true,
            'fallback_allowed' => false,
            'rollback_supported_to' => self::RECONCILIATION_ROLLBACK_TO,
        ];
    }

    /**
     * Authorizes a read of the counterparty reconciliation comparison for an explicit `(pair, period, timeZone, currency)`
     * strictly under `aifina_company_reconciliation_tab` and `aifina.reconciliation.read` (`C67c`, `Z307`, `Z311`).
     *
     * Never falls back to `aifina_deal_postings_tab`, `aifina_main_nav`, `aifina_counterparty_balance_widget`,
     * or any other entity link type. Retaining `aifina.ledger.read` without `aifina.reconciliation.read`
     * still fails closed with `403 aifina.reconciliation.access_denied` (`period_hidden = true`, `rows_hidden = true`).
     *
     * @param ?array<string, mixed> $resolvedPair
     * @param ?list<string> $enabledPlacementCodes
     * @param list<string> $enabledCompanyIds
     * @param array<string, list<string>> $disabledPlacementsByCompany
     * @return array{
     *   authorized: bool,
     *   contract_version: string,
     *   placement_code: string,
     *   method: 'GET',
     *   path: string,
     *   required_capability: string,
     *   permissions_version: string,
     *   policy_epoch: int,
     *   company_ref: string,
     *   company_id: string,
     *   org_id: string,
     *   party_id: string,
     *   contract_id: string,
     *   book_code: string,
     *   period_start: string,
     *   period_end: string,
     *   time_zone: string,
     *   currency: string,
     *   sign_rule: string,
     *   fallback_used: bool,
     *   effects_created: int,
     *   rollback_supported_to: string
     * }
     */
    #[\NoDiscard]
    public function resolveCompanyReconciliationRead(
        InstalledApp $app,
        PlacementMatchContext $ctx,
        string $companyRef,
        string $periodStart,
        string $periodEnd,
        string $timeZone,
        string $currency,
        ?array $resolvedPair = null,
        ?string $permissionsVersion = null,
        bool $f1ReadOnlyProfile = false,
        string $adapterVersion = self::ADAPTER_V1_VERSION,
        string $uiSchemaVersion = self::UI_SCHEMA_VERSION,
        string $transportVersion = self::TRANSPORT_VERSION,
        ?array $enabledPlacementCodes = null,
        array $enabledCompanyIds = [],
        array $disabledPlacementsByCompany = [],
    ): array {
        $effectivePermVersion = $this->resolvePermissionsVersion($ctx, $permissionsVersion);
        $normalizedRef = str_starts_with($companyRef, 'urn:flex:entity:')
            ? substr($companyRef, strlen('urn:flex:entity:'))
            : $companyRef;

        $parts = explode(':', $normalizedRef, 2);
        if (count($parts) !== 2 || $parts[0] !== self::RECONCILIATION_ENTITY_TYPE || preg_match(self::UUIDV7_PATTERN, $parts[1]) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.reconciliation_entity_type_invalid',
                detail: 'Reconciliation read requires an explicit sales.company UUIDv7 target; fallback link types are forbidden.',
                context: $this->reconciliationRefusalContext(
                    permissionsVersion: $effectivePermVersion,
                    policyEpoch: $ctx->roleEpoch,
                    returnEntityRef: $normalizedRef,
                    periodHidden: true,
                    recoveryAction: 'contact_admin',
                    contractCode: 'aifina.reconciliation.period_invalid',
                ),
                httpStatusOverride: 422,
            );
        }
        $targetCompanyId = $parts[1];

        if ($targetCompanyId !== $ctx->activeCompanyId) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'aifina.reconciliation_access_denied',
                detail: 'Reconciliation request company does not match the active company context.',
                context: $this->reconciliationRefusalContext(
                    permissionsVersion: $effectivePermVersion,
                    policyEpoch: $ctx->roleEpoch,
                    returnEntityRef: self::RECONCILIATION_ENTITY_TYPE.':'.$ctx->activeCompanyId,
                    periodHidden: true,
                    recoveryAction: 'contact_admin',
                    contractCode: 'aifina.reconciliation.access_denied',
                ),
                httpStatusOverride: 403,
            );
        }

        $scopedCtx = new PlacementMatchContext(
            accountId: $ctx->accountId,
            actorUserId: $ctx->actorUserId,
            activeCompanyId: $ctx->activeCompanyId,
            slot: 'entity.card.tab',
            entityRef: $normalizedRef,
            roleEpoch: $ctx->roleEpoch,
            appSeatEpoch: $ctx->appSeatEpoch,
            activeCapabilities: $ctx->activeCapabilities,
            assignedAppSlots: $ctx->assignedAppSlots,
            entitledTariffSlots: $ctx->entitledTariffSlots,
            entitledFeatures: $ctx->entitledFeatures,
            isAccountOwner: $ctx->isAccountOwner,
            fieldPolicy: $ctx->fieldPolicy,
            rawSduiPayloadsByCode: null,
        );

        $requestedCodes = $enabledPlacementCodes ?? [self::RECONCILIATION_PLACEMENT_CODE];
        $allowedCodes = in_array(self::RECONCILIATION_PLACEMENT_CODE, $requestedCodes, true)
            ? [self::RECONCILIATION_PLACEMENT_CODE]
            : [];

        $matched = $this->resolveInstalledPlacements(
            app: $app,
            ctx: $scopedCtx,
            f1ReadOnlyProfile: $f1ReadOnlyProfile,
            adapterVersion: $adapterVersion,
            uiSchemaVersion: $uiSchemaVersion,
            transportVersion: $transportVersion,
            enabledPlacementCodes: $allowedCodes,
            enabledCompanyIds: $enabledCompanyIds,
            disabledPlacementsByCompany: $disabledPlacementsByCompany,
        );

        // Strictly require the exact reconciliation tab placement; never substitute another link/tab.
        if (
            count($matched) !== 1
            || $matched[0]->placementId !== self::RECONCILIATION_PLACEMENT_CODE
            || $matched[0]->requiredPermission !== self::RECONCILIATION_REQUIRED_CAPABILITY
        ) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'aifina.reconciliation_access_denied',
                detail: 'Placement "aifina_company_reconciliation_tab" is closed without active aifina.reconciliation.read, seat, feature, company scope, and compatible version.',
                context: $this->reconciliationRefusalContext(
                    permissionsVersion: $effectivePermVersion,
                    policyEpoch: $ctx->roleEpoch,
                    returnEntityRef: $normalizedRef,
                    periodHidden: true,
                    recoveryAction: 'contact_admin',
                    contractCode: 'aifina.reconciliation.access_denied',
                ),
                httpStatusOverride: 403,
            );
        }

        // Validate explicit period, IANA timezone, and ISO 4217 currency.
        if (! $this->isValidIsoDate($periodStart) || ! $this->isValidIsoDate($periodEnd) || $periodStart > $periodEnd) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.reconciliation_period_invalid',
                detail: 'Reconciliation periodStart and periodEnd must be valid ISO dates with periodStart <= periodEnd.',
                context: $this->reconciliationRefusalContext(
                    permissionsVersion: $effectivePermVersion,
                    policyEpoch: $ctx->roleEpoch,
                    returnEntityRef: $normalizedRef,
                    periodHidden: false,
                    recoveryAction: 'reselect_period_from_start',
                    contractCode: 'aifina.reconciliation.period_invalid',
                ),
                httpStatusOverride: 422,
            );
        }

        if (trim($timeZone) === '' || ! in_array($timeZone, DateTimeZone::listIdentifiers(), true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.reconciliation_period_invalid',
                detail: 'Reconciliation timeZone must be a valid IANA timezone identifier.',
                context: $this->reconciliationRefusalContext(
                    permissionsVersion: $effectivePermVersion,
                    policyEpoch: $ctx->roleEpoch,
                    returnEntityRef: $normalizedRef,
                    periodHidden: false,
                    recoveryAction: 'reselect_period_from_start',
                    contractCode: 'aifina.reconciliation.period_invalid',
                ),
                httpStatusOverride: 422,
            );
        }

        if (preg_match(self::CURRENCY_CODE_PATTERN, $currency) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.reconciliation_currency_mismatch',
                detail: 'Reconciliation currency must be an explicit 3-letter ISO 4217 code.',
                context: $this->reconciliationRefusalContext(
                    permissionsVersion: $effectivePermVersion,
                    policyEpoch: $ctx->roleEpoch,
                    returnEntityRef: $normalizedRef,
                    periodHidden: false,
                    recoveryAction: 'fix_currency_filter',
                    contractCode: 'aifina.reconciliation.currency_mismatch',
                ),
                httpStatusOverride: 422,
            );
        }

        // Validate unambiguous counterparty pair binding (missing or ambiguous link => 409, rows hidden, zero fallback).
        $orgId = is_array($resolvedPair) && isset($resolvedPair['org_id']) && is_string($resolvedPair['org_id'])
            ? trim($resolvedPair['org_id'])
            : '';
        $partyId = is_array($resolvedPair) && isset($resolvedPair['party_id']) && is_string($resolvedPair['party_id'])
            ? trim($resolvedPair['party_id'])
            : '';
        $contractId = is_array($resolvedPair) && isset($resolvedPair['contract_id']) && is_string($resolvedPair['contract_id'])
            ? trim($resolvedPair['contract_id'])
            : '';
        $pairCount = is_array($resolvedPair) && array_key_exists('pair_count', $resolvedPair)
            ? (int) $resolvedPair['pair_count']
            : 1;
        $bookCode = is_array($resolvedPair) && isset($resolvedPair['book_code']) && is_string($resolvedPair['book_code'])
            ? trim($resolvedPair['book_code'])
            : self::RECONCILIATION_BOOK_CODE;

        if ($resolvedPair === null || $pairCount !== 1 || $orgId === '' || $partyId === '' || $contractId === '' || $bookCode !== self::RECONCILIATION_BOOK_CODE) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'aifina.reconciliation_pair_link_missing',
                detail: 'Reconciliation counterparty pair link is missing or ambiguous; restore pair link or contact administrator.',
                context: $this->reconciliationRefusalContext(
                    permissionsVersion: $effectivePermVersion,
                    policyEpoch: $ctx->roleEpoch,
                    returnEntityRef: $normalizedRef,
                    periodHidden: false,
                    recoveryAction: 'setup_or_contact_admin',
                    contractCode: 'aifina.reconciliation.pair_link_missing',
                ),
                httpStatusOverride: 409,
            );
        }

        return [
            'authorized' => true,
            'contract_version' => self::RECONCILIATION_CONTRACT_VERSION,
            'placement_code' => self::RECONCILIATION_PLACEMENT_CODE,
            'method' => 'GET',
            'path' => self::RECONCILIATION_READ_PATH,
            'required_capability' => self::RECONCILIATION_REQUIRED_CAPABILITY,
            'permissions_version' => $effectivePermVersion,
            'policy_epoch' => $ctx->roleEpoch,
            'company_ref' => $normalizedRef,
            'company_id' => $targetCompanyId,
            'org_id' => $orgId,
            'party_id' => $partyId,
            'contract_id' => $contractId,
            'book_code' => self::RECONCILIATION_BOOK_CODE,
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'time_zone' => $timeZone,
            'currency' => $currency,
            'sign_rule' => self::RECONCILIATION_SIGN_RULE,
            'fallback_used' => false,
            'effects_created' => 0,
            'rollback_supported_to' => self::RECONCILIATION_ROLLBACK_TO,
        ];
    }

    /**
     * Executes a read-only reconciliation comparison fetch guarded by BOTH pre-flight and post-flight
     * `resolveCompanyReconciliationRead()` checks (`C67c`, `Z307`, `Z311`).
     *
     * Discards delayed responses if access, seat, feature, company scope, placement toggle, version,
     * or pair link changed during upstream latency, and validates `reconciliation.comparison.v1` invariants.
     *
     * @param ?array<string, mixed> $resolvedPair
     * @param Closure(array<string, mixed>): array<string, mixed> $comparisonFetcher
     * @param ?Closure(): array{
     *   app: InstalledApp,
     *   context: PlacementMatchContext,
     *   resolved_pair: ?array<string, mixed>,
     *   permissions_version?: ?string,
     *   f1_read_only_profile?: bool,
     *   adapter_version?: string,
     *   ui_schema_version?: string,
     *   transport_version?: string,
     *   enabled_placement_codes?: ?list<string>,
     *   enabled_company_ids?: list<string>,
     *   disabled_placements_by_company?: array<string, list<string>>
     * } $postFlightStateProvider
     * @param ?list<string> $enabledPlacementCodes
     * @param list<string> $enabledCompanyIds
     * @param array<string, list<string>> $disabledPlacementsByCompany
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function authorizeAndExecuteReconciliationRead(
        InstalledApp $app,
        PlacementMatchContext $ctx,
        string $companyRef,
        string $periodStart,
        string $periodEnd,
        string $timeZone,
        string $currency,
        ?array $resolvedPair,
        Closure $comparisonFetcher,
        ?Closure $postFlightStateProvider = null,
        ?string $permissionsVersion = null,
        bool $f1ReadOnlyProfile = false,
        string $adapterVersion = self::ADAPTER_V1_VERSION,
        string $uiSchemaVersion = self::UI_SCHEMA_VERSION,
        string $transportVersion = self::TRANSPORT_VERSION,
        ?array $enabledPlacementCodes = null,
        array $enabledCompanyIds = [],
        array $disabledPlacementsByCompany = [],
    ): array {
        $authorized = $this->resolveCompanyReconciliationRead(
            app: $app,
            ctx: $ctx,
            companyRef: $companyRef,
            periodStart: $periodStart,
            periodEnd: $periodEnd,
            timeZone: $timeZone,
            currency: $currency,
            resolvedPair: $resolvedPair,
            permissionsVersion: $permissionsVersion,
            f1ReadOnlyProfile: $f1ReadOnlyProfile,
            adapterVersion: $adapterVersion,
            uiSchemaVersion: $uiSchemaVersion,
            transportVersion: $transportVersion,
            enabledPlacementCodes: $enabledPlacementCodes,
            enabledCompanyIds: $enabledCompanyIds,
            disabledPlacementsByCompany: $disabledPlacementsByCompany,
        );

        $response = $comparisonFetcher($authorized);

        // Post-flight check BEFORE returning any rows/period from a delayed response (Z311).
        $effectiveAuthorized = $authorized;
        if ($postFlightStateProvider !== null) {
            $postState = $postFlightStateProvider();
            $effectiveAuthorized = $this->resolveCompanyReconciliationRead(
                app: $postState['app'],
                ctx: $postState['context'],
                companyRef: $companyRef,
                periodStart: $periodStart,
                periodEnd: $periodEnd,
                timeZone: $timeZone,
                currency: $currency,
                resolvedPair: $postState['resolved_pair'],
                permissionsVersion: $postState['permissions_version'] ?? null,
                f1ReadOnlyProfile: $postState['f1_read_only_profile'] ?? $f1ReadOnlyProfile,
                adapterVersion: $postState['adapter_version'] ?? $adapterVersion,
                uiSchemaVersion: $postState['ui_schema_version'] ?? $uiSchemaVersion,
                transportVersion: $postState['transport_version'] ?? $transportVersion,
                enabledPlacementCodes: $postState['enabled_placement_codes'] ?? $enabledPlacementCodes,
                enabledCompanyIds: $postState['enabled_company_ids'] ?? $enabledCompanyIds,
                disabledPlacementsByCompany: $postState['disabled_placements_by_company'] ?? $disabledPlacementsByCompany,
            );
        }

        $this->assertValidReconciliationComparisonResponse($response, $effectiveAuthorized);

        return $response;
    }

    /**
     * @param array<string, mixed> $response
     * @param array<string, mixed> $authorized
     */
    private function assertValidReconciliationComparisonResponse(array $response, array $authorized): void
    {
        $permVersion = (string) $authorized['permissions_version'];
        $policyEpoch = (int) $authorized['policy_epoch'];
        $companyRef = (string) $authorized['company_ref'];

        if (($response['kind'] ?? null) === 'problem') {
            $status = (int) ($response['status'] ?? 403);
            $safeStatus = in_array($status, [403, 404, 409, 422], true) ? $status : 403;
            $rawCode = is_string($response['code'] ?? null) && $response['code'] !== ''
                ? $response['code']
                : 'aifina.reconciliation.access_denied';
            $domainCode = match ($rawCode) {
                'aifina.reconciliation.access_denied' => 'aifina.reconciliation_access_denied',
                'aifina.reconciliation.not_found' => 'aifina.reconciliation_not_found',
                'aifina.reconciliation.pair_link_missing' => 'aifina.reconciliation_pair_link_missing',
                'aifina.reconciliation.snapshot_stale' => 'aifina.reconciliation_snapshot_stale',
                'aifina.reconciliation.currency_mismatch' => 'aifina.reconciliation_currency_mismatch',
                'aifina.reconciliation.period_invalid' => 'aifina.reconciliation_period_invalid',
                default => preg_match('/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/D', $rawCode) === 1
                    ? $rawCode
                    : 'aifina.reconciliation_access_denied',
            };
            $recovery = is_string($response['recoveryAction'] ?? null) && $response['recoveryAction'] !== ''
                ? $response['recoveryAction']
                : ($safeStatus === 409 ? 'setup_or_contact_admin' : 'contact_admin');
            $periodHidden = $safeStatus === 403 ? true : (bool) ($response['periodHidden'] ?? false);

            throw new DomainProblem(
                category: match ($safeStatus) {
                    403 => ProblemCategory::Authorization,
                    404 => ProblemCategory::NotFound,
                    409 => ProblemCategory::Conflict,
                    default => ProblemCategory::Validation,
                },
                errorCode: $domainCode,
                detail: is_string($response['detail'] ?? null) && $response['detail'] !== ''
                    ? $response['detail']
                    : 'Reconciliation upstream refused the request.',
                context: $this->reconciliationRefusalContext(
                    permissionsVersion: is_string($response['rightsVersion'] ?? null) ? $response['rightsVersion'] : $permVersion,
                    policyEpoch: is_int($response['policyEpoch'] ?? null) ? $response['policyEpoch'] : $policyEpoch,
                    returnEntityRef: $companyRef,
                    periodHidden: $periodHidden,
                    recoveryAction: $recovery,
                    contractCode: $rawCode,
                ),
                httpStatusOverride: $safeStatus,
            );
        }

        if (
            ($response['contractVersion'] ?? null) !== self::RECONCILIATION_CONTRACT_VERSION
            || ($response['kind'] ?? null) !== 'comparison'
            || ($response['requiredCapability'] ?? null) !== self::RECONCILIATION_REQUIRED_CAPABILITY
            || ($response['signRule'] ?? null) !== self::RECONCILIATION_SIGN_RULE
            || ($response['effectsCount'] ?? null) !== 0
            || ($response['rollbackSupportedTo'] ?? null) !== self::RECONCILIATION_ROLLBACK_TO
        ) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.reconciliation_contract_invalid',
                detail: 'Reconciliation response does not match reconciliation.comparison.v1 contract invariants.',
                context: $this->reconciliationRefusalContext($permVersion, $policyEpoch, $companyRef, true, 'contact_admin'),
                httpStatusOverride: 422,
            );
        }

        if (
            ($response['companyRef'] ?? null) !== $authorized['company_id']
            || ($response['orgId'] ?? null) !== $authorized['org_id']
            || ($response['partyId'] ?? null) !== $authorized['party_id']
            || ($response['contractId'] ?? null) !== $authorized['contract_id']
            || ($response['periodStart'] ?? null) !== $authorized['period_start']
            || ($response['periodEnd'] ?? null) !== $authorized['period_end']
            || ($response['timeZone'] ?? null) !== $authorized['time_zone']
        ) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'aifina.reconciliation_scope_mismatch',
                detail: 'Reconciliation response scope, pair, or period does not match the authorized request.',
                context: $this->reconciliationRefusalContext($permVersion, $policyEpoch, $companyRef, true, 'reselect_period_from_start', 'aifina.reconciliation.snapshot_stale'),
                httpStatusOverride: 409,
            );
        }

        $expectedCurrency = (string) $authorized['currency'];
        if (($response['currency'] ?? null) !== $expectedCurrency) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.reconciliation_currency_mismatch',
                detail: 'Reconciliation response currency does not match the requested filter.',
                context: $this->reconciliationRefusalContext($permVersion, $policyEpoch, $companyRef, false, 'fix_currency_filter', 'aifina.reconciliation.currency_mismatch'),
                httpStatusOverride: 422,
            );
        }

        $status = $response['comparisonStatus'] ?? null;
        $rows = $response['rows'] ?? null;
        $totals = $response['totals'] ?? null;
        $counterpartySource = $response['counterpartySource'] ?? null;

        if ($status === 'NO_COUNTERPARTY_DATA') {
            if ($counterpartySource !== null || $rows !== [] || $totals !== null) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'aifina.reconciliation_contract_invalid',
                    detail: 'NO_COUNTERPARTY_DATA must not fabricate counterparty rows or zero totals.',
                    context: $this->reconciliationRefusalContext($permVersion, $policyEpoch, $companyRef, false, 'contact_admin'),
                    httpStatusOverride: 422,
                );
            }

            return;
        }

        if (! in_array($status, ['COMPARED_MATCHED', 'COMPARED_WITH_DISCREPANCIES'], true)
            || ! is_array($counterpartySource)
            || ! is_array($rows)
            || ! array_is_list($rows)
            || ! is_array($totals)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.reconciliation_contract_invalid',
                detail: 'Compared reconciliation response requires verified counterpartySource, rows list, and totals.',
                context: $this->reconciliationRefusalContext($permVersion, $policyEpoch, $companyRef, false, 'contact_admin'),
                httpStatusOverride: 422,
            );
        }

        foreach ($rows as $row) {
            if (! is_array($row)
                || ($row['currency'] ?? null) !== $expectedCurrency
                || ($row['signRule'] ?? null) !== self::RECONCILIATION_SIGN_RULE
                || ! is_array($row['ourAmount'] ?? null)
                || ! is_array($row['counterpartyAmount'] ?? null)
                || ! is_array($row['discrepancy'] ?? null)
                || ($row['ourAmount']['currency'] ?? null) !== $expectedCurrency
                || ($row['counterpartyAmount']['currency'] ?? null) !== $expectedCurrency
                || ($row['discrepancy']['currency'] ?? null) !== $expectedCurrency) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'aifina.reconciliation_currency_mismatch',
                    detail: 'Reconciliation row currency or signRule violates contract invariants.',
                    context: $this->reconciliationRefusalContext($permVersion, $policyEpoch, $companyRef, false, 'fix_currency_filter', 'aifina.reconciliation.currency_mismatch'),
                    httpStatusOverride: 422,
                );
            }

            $expectedDiff = $this->subtractMinorStrings(
                (string) ($row['ourAmount']['minor'] ?? ''),
                (string) ($row['counterpartyAmount']['minor'] ?? ''),
                $permVersion,
                $policyEpoch,
                $companyRef,
            );
            if (($row['discrepancy']['minor'] ?? null) !== $expectedDiff) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'aifina.reconciliation_contract_invalid',
                    detail: 'Reconciliation row discrepancy does not match OUR_MINUS_COUNTERPARTY.',
                    context: $this->reconciliationRefusalContext($permVersion, $policyEpoch, $companyRef, false, 'contact_admin'),
                    httpStatusOverride: 422,
                );
            }
        }

        if (
            ! is_array($totals['ourClosing'] ?? null)
            || ! is_array($totals['counterpartyClosing'] ?? null)
            || ! is_array($totals['totalDiscrepancy'] ?? null)
            || ($totals['ourClosing']['currency'] ?? null) !== $expectedCurrency
            || ($totals['counterpartyClosing']['currency'] ?? null) !== $expectedCurrency
            || ($totals['totalDiscrepancy']['currency'] ?? null) !== $expectedCurrency
        ) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.reconciliation_currency_mismatch',
                detail: 'Reconciliation totals currency violates contract invariants.',
                context: $this->reconciliationRefusalContext($permVersion, $policyEpoch, $companyRef, false, 'fix_currency_filter', 'aifina.reconciliation.currency_mismatch'),
                httpStatusOverride: 422,
            );
        }

        $expectedTotalDiff = $this->subtractMinorStrings(
            (string) ($totals['ourClosing']['minor'] ?? ''),
            (string) ($totals['counterpartyClosing']['minor'] ?? ''),
            $permVersion,
            $policyEpoch,
            $companyRef,
        );
        if (($totals['totalDiscrepancy']['minor'] ?? null) !== $expectedTotalDiff) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.reconciliation_contract_invalid',
                detail: 'Reconciliation totals discrepancy does not match OUR_MINUS_COUNTERPARTY.',
                context: $this->reconciliationRefusalContext($permVersion, $policyEpoch, $companyRef, false, 'contact_admin'),
                httpStatusOverride: 422,
            );
        }
    }

    private function subtractMinorStrings(
        string $ourMinor,
        string $counterpartyMinor,
        string $permVersion,
        int $policyEpoch,
        string $companyRef,
    ): string {
        if (preg_match(self::INTEGER_MINOR_PATTERN, $ourMinor) !== 1
            || preg_match(self::INTEGER_MINOR_PATTERN, $counterpartyMinor) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.reconciliation_contract_invalid',
                detail: 'Reconciliation minor amounts must be canonical integer strings.',
                context: $this->reconciliationRefusalContext($permVersion, $policyEpoch, $companyRef, false, 'contact_admin'),
                httpStatusOverride: 422,
            );
        }

        $a = filter_var($ourMinor, FILTER_VALIDATE_INT);
        $b = filter_var($counterpartyMinor, FILTER_VALIDATE_INT);
        $halfMax = intdiv(PHP_INT_MAX, 2);
        if (! is_int($a) || ! is_int($b) || $a > $halfMax || $a < -$halfMax || $b > $halfMax || $b < -$halfMax) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.reconciliation_amount_overflow',
                detail: 'Reconciliation minor amount exceeds safe signed integer range.',
                context: $this->reconciliationRefusalContext($permVersion, $policyEpoch, $companyRef, false, 'contact_admin'),
                httpStatusOverride: 422,
            );
        }

        return (string) ($a - $b);
    }

    private function isValidIsoDate(string $value): bool
    {
        if (preg_match(self::ISO_DATE_PATTERN, $value) !== 1) {
            return false;
        }
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));

        return $dt !== false && $dt->format('Y-m-d') === $value;
    }

    private function resolvePermissionsVersion(PlacementMatchContext $ctx, ?string $permissionsVersion): string
    {
        if ($permissionsVersion !== null && trim($permissionsVersion) !== '') {
            return trim($permissionsVersion);
        }

        return sprintf('epoch:%d:seat:%d', $ctx->roleEpoch, $ctx->appSeatEpoch);
    }

    /**
     * @return array{
     *   placement_code: string,
     *   required_capability: string,
     *   permissions_version: string,
     *   policy_epoch: int,
     *   period_hidden: bool,
     *   rows_hidden: true,
     *   recovery_action: string,
     *   return_entity_ref: string,
     *   effects_created: 0,
     *   fallback_used: false,
     *   rollback_supported_to: string,
     *   contract_code?: string
     * }
     */
    private function reconciliationRefusalContext(
        string $permissionsVersion,
        int $policyEpoch,
        string $returnEntityRef,
        bool $periodHidden,
        string $recoveryAction,
        ?string $contractCode = null,
    ): array {
        $context = [
            'placement_code' => self::RECONCILIATION_PLACEMENT_CODE,
            'required_capability' => self::RECONCILIATION_REQUIRED_CAPABILITY,
            'permissions_version' => $permissionsVersion,
            'policy_epoch' => $policyEpoch,
            'period_hidden' => $periodHidden,
            'rows_hidden' => true,
            'recovery_action' => $recoveryAction,
            'return_entity_ref' => $returnEntityRef,
            'effects_created' => 0,
            'fallback_used' => false,
            'rollback_supported_to' => self::RECONCILIATION_ROLLBACK_TO,
        ];
        if ($contractCode !== null) {
            $context['contract_code'] = $contractCode;
        }

        return $context;
    }

    /**
     * Canonical read-only registration descriptor for `aifina_settings_panel` connection status
     * diagnostics (`C69b`, `Z309`, `Z311`). Strictly requires `aifina.settings.manage`, personal
     * `app:accounting` seat, single confirmed `m3` pair, and forbids rebinding or transfer rights.
     *
     * @return array{
     *   placement_code: string,
     *   contract_version: string,
     *   method: 'GET',
     *   path: string,
     *   slot: string,
     *   required_capability: string,
     *   required_app_seat: bool,
     *   min_tariff_feature: string,
     *   read_only: bool,
     *   allows_rebind: bool,
     *   grants_transfer_rights: bool,
     *   single_pair_only: bool,
     *   fallback_allowed: bool,
     *   return_parent: string
     * }
     */
    #[\NoDiscard]
    public static function connectionStatusReadSpec(): array
    {
        return [
            'placement_code' => self::CONNECTION_STATUS_PLACEMENT_CODE,
            'contract_version' => self::CONNECTION_STATUS_CONTRACT_VERSION,
            'method' => 'GET',
            'path' => self::CONNECTION_STATUS_READ_PATH,
            'slot' => self::CONNECTION_STATUS_SLOT,
            'required_capability' => self::CONNECTION_STATUS_REQUIRED_CAPABILITY,
            'required_app_seat' => true,
            'min_tariff_feature' => self::MIN_TARIFF_FEATURE,
            'read_only' => true,
            'allows_rebind' => false,
            'grants_transfer_rights' => false,
            'single_pair_only' => true,
            'fallback_allowed' => false,
            'return_parent' => self::CONNECTION_STATUS_RETURN_PARENT,
        ];
    }

    /**
     * Authorizes read-only connection status diagnostics for `aifina_settings_panel` (`C69b`, `Z309`, `Z311`).
     *
     * Enforces:
     * - active `aifina.settings.manage`, personal `app:accounting` seat (zero owner bypass), feature,
     *   company scope, placement toggle, compatible v1/v2 version tuple, and non-F1 profile;
     * - zero rebind / org-change / transfer capability even with `aifina.settings.manage`;
     * - strictly one confirmed `m3` binding (0 => missing, >1 => ambiguous, existing binding preserved).
     *
     * @param list<array<string, mixed>> $pairBindings
     * @param ?array<string, mixed> $seatSnapshot
     * @param ?list<string> $enabledPlacementCodes
     * @param list<string> $enabledCompanyIds
     * @param array<string, list<string>> $disabledPlacementsByCompany
     * @return array{
     *   authorized: true,
     *   contract_version: string,
     *   placement_code: string,
     *   method: 'GET',
     *   path: string,
     *   required_capability: string,
     *   permissions_version: string,
     *   policy_epoch: int,
     *   app_seat_epoch: int,
     *   company_id: string,
     *   installation_id: string,
     *   org_id: string,
     *   environment: string,
     *   mapping_version: string,
     *   mapping_confirmed: true,
     *   assignment_epoch: int,
     *   owner_decision_confirmed: bool,
     *   owner_contact: ?string,
     *   seat: array<string, mixed>,
     *   read_only: true,
     *   allows_rebind: false,
     *   grants_transfer_rights: false,
     *   existing_pair_preserved: true,
     *   fallback_used: false,
     *   effects_created: 0,
     *   return_parent: string
     * }
     */
    #[\NoDiscard]
    public function resolveConnectionStatusRead(
        InstalledApp $app,
        PlacementMatchContext $ctx,
        array $pairBindings,
        string $requestedAction = self::CONNECTION_STATUS_ALLOWED_ACTION,
        ?string $targetOrgId = null,
        ?array $seatSnapshot = null,
        ?string $permissionsVersion = null,
        ?int $expectedRoleEpoch = null,
        bool $f1ReadOnlyProfile = false,
        string $adapterVersion = self::ADAPTER_V1_VERSION,
        string $uiSchemaVersion = self::UI_SCHEMA_VERSION,
        string $transportVersion = self::TRANSPORT_VERSION,
        ?array $enabledPlacementCodes = null,
        array $enabledCompanyIds = [],
        array $disabledPlacementsByCompany = [],
    ): array {
        $effectivePermVersion = $this->resolvePermissionsVersion($ctx, $permissionsVersion);

        if ($expectedRoleEpoch !== null && $ctx->roleEpoch !== $expectedRoleEpoch) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'aifina.connection_status_access_denied',
                detail: 'Role epoch changed during connection diagnostics; reload settings after new admission.',
                context: $this->connectionStatusRefusalContext(
                    permissionsVersion: $effectivePermVersion,
                    policyEpoch: $ctx->roleEpoch,
                    recoveryAction: 'reload_after_admission',
                    existingPairPreserved: true,
                ),
                httpStatusOverride: 403,
            );
        }

        $scopedCtx = new PlacementMatchContext(
            accountId: $ctx->accountId,
            actorUserId: $ctx->actorUserId,
            activeCompanyId: $ctx->activeCompanyId,
            slot: self::CONNECTION_STATUS_SLOT,
            entityRef: null,
            roleEpoch: $ctx->roleEpoch,
            appSeatEpoch: $ctx->appSeatEpoch,
            activeCapabilities: $ctx->activeCapabilities,
            assignedAppSlots: $ctx->assignedAppSlots,
            entitledTariffSlots: $ctx->entitledTariffSlots,
            entitledFeatures: $ctx->entitledFeatures,
            isAccountOwner: $ctx->isAccountOwner,
            fieldPolicy: $ctx->fieldPolicy,
            rawSduiPayloadsByCode: null,
        );

        $requestedCodes = $enabledPlacementCodes ?? [self::CONNECTION_STATUS_PLACEMENT_CODE];
        $allowedCodes = in_array(self::CONNECTION_STATUS_PLACEMENT_CODE, $requestedCodes, true)
            ? [self::CONNECTION_STATUS_PLACEMENT_CODE]
            : [];

        $matched = $this->resolveInstalledPlacements(
            app: $app,
            ctx: $scopedCtx,
            f1ReadOnlyProfile: $f1ReadOnlyProfile,
            adapterVersion: $adapterVersion,
            uiSchemaVersion: $uiSchemaVersion,
            transportVersion: $transportVersion,
            enabledPlacementCodes: $allowedCodes,
            enabledCompanyIds: $enabledCompanyIds,
            disabledPlacementsByCompany: $disabledPlacementsByCompany,
        );

        if (
            count($matched) !== 1
            || $matched[0]->placementId !== self::CONNECTION_STATUS_PLACEMENT_CODE
            || $matched[0]->requiredPermission !== self::CONNECTION_STATUS_REQUIRED_CAPABILITY
        ) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'aifina.connection_status_access_denied',
                detail: 'Placement "aifina_settings_panel" is closed without active aifina.settings.manage, personal app:accounting seat, feature, company scope, and compatible version.',
                context: $this->connectionStatusRefusalContext(
                    permissionsVersion: $effectivePermVersion,
                    policyEpoch: $ctx->roleEpoch,
                    recoveryAction: 'contact_admin',
                    existingPairPreserved: true,
                ),
                httpStatusOverride: 403,
            );
        }

        // Reject any rebind / org-change / mutation action BEFORE touching bindings or calling upstream.
        // Even `aifina.settings.manage` never grants rebinding or transfer rights.
        $normalizedAction = strtolower(trim($requestedAction));
        if ($normalizedAction !== self::CONNECTION_STATUS_ALLOWED_ACTION) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'aifina.connection_rebind_forbidden',
                detail: 'Connection status panel is strictly read-only; even aifina.settings.manage does not allow rebinding or changing the organization.',
                context: $this->connectionStatusRefusalContext(
                    permissionsVersion: $effectivePermVersion,
                    policyEpoch: $ctx->roleEpoch,
                    recoveryAction: 'verify_o4_and_retry_diagnostics',
                    existingPairPreserved: true,
                    extra: ['requested_action' => $normalizedAction, 'allows_rebind' => false],
                ),
                httpStatusOverride: 403,
            );
        }

        $binding = $this->validateSingleConfirmedBinding(
            pairBindings: $pairBindings,
            activeCompanyId: $ctx->activeCompanyId,
            permissionsVersion: $effectivePermVersion,
            policyEpoch: $ctx->roleEpoch,
        );

        if ($targetOrgId !== null && trim($targetOrgId) !== '' && trim($targetOrgId) !== $binding['org_id']) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'aifina.connection_rebind_forbidden',
                detail: 'Changing organization from the connection status panel is forbidden; existing pair binding is preserved.',
                context: $this->connectionStatusRefusalContext(
                    permissionsVersion: $effectivePermVersion,
                    policyEpoch: $ctx->roleEpoch,
                    recoveryAction: 'verify_o4_and_retry_diagnostics',
                    existingPairPreserved: true,
                    ownerContact: $binding['owner_contact'],
                    extra: ['allows_rebind' => false, 'bound_org_id' => $binding['org_id']],
                ),
                httpStatusOverride: 403,
            );
        }

        if ($seatSnapshot !== null) {
            $this->assertNoForbiddenSecretKeys($seatSnapshot, $effectivePermVersion, $ctx->roleEpoch);
        }

        return [
            'authorized' => true,
            'contract_version' => self::CONNECTION_STATUS_CONTRACT_VERSION,
            'placement_code' => self::CONNECTION_STATUS_PLACEMENT_CODE,
            'method' => 'GET',
            'path' => self::CONNECTION_STATUS_READ_PATH,
            'required_capability' => self::CONNECTION_STATUS_REQUIRED_CAPABILITY,
            'permissions_version' => $effectivePermVersion,
            'policy_epoch' => $ctx->roleEpoch,
            'app_seat_epoch' => $ctx->appSeatEpoch,
            'company_id' => $ctx->activeCompanyId,
            'installation_id' => $binding['installation_id'],
            'org_id' => $binding['org_id'],
            'environment' => $binding['environment'],
            'mapping_version' => $binding['mapping_version'],
            'mapping_confirmed' => true,
            'assignment_epoch' => $binding['assignment_epoch'],
            'owner_decision_confirmed' => $binding['owner_decision_confirmed'],
            'owner_contact' => $binding['owner_contact'],
            'seat' => $this->sanitizeSeatSnapshot($seatSnapshot, $ctx->appSeatEpoch),
            'read_only' => true,
            'allows_rebind' => false,
            'grants_transfer_rights' => false,
            'existing_pair_preserved' => true,
            'fallback_used' => false,
            'effects_created' => 0,
            'return_parent' => self::CONNECTION_STATUS_RETURN_PARENT,
        ];
    }

    /**
     * Collects connection status diagnostics for ONE confirmed `m3` pair (`C69b`, `Z309`, `Z311`),
     * linking installation confirmation (`m3`), personal seat status, API availability/freshness,
     * last reconciliation position, and unfinished intent / unknown `o4` warnings without credentials
     * or transfer/rebind rights.
     *
     * Runs `resolveConnectionStatusRead()` BOTH pre-flight and post-flight so delayed responses are
     * discarded when feature, seat, capability, company, role epoch, placement toggle, version, or pair
     * changes in flight.
     *
     * @param list<array<string, mixed>> $pairBindings
     * @param Closure(array<string, mixed>): array<string, mixed> $apiStatusFetcher
     * @param list<array<string, mixed>> $syncIntents
     * @param ?array<string, mixed> $localReconciliationPosition
     * @param ?array<string, mixed> $seatSnapshot
     * @param ?Closure(): array{
     *   app: InstalledApp,
     *   context: PlacementMatchContext,
     *   pair_bindings: list<array<string, mixed>>,
     *   seat_snapshot?: ?array<string, mixed>,
     *   permissions_version?: ?string,
     *   f1_read_only_profile?: bool,
     *   adapter_version?: string,
     *   ui_schema_version?: string,
     *   transport_version?: string,
     *   enabled_placement_codes?: ?list<string>,
     *   enabled_company_ids?: list<string>,
     *   disabled_placements_by_company?: array<string, list<string>>
     * } $postFlightStateProvider
     * @param ?list<string> $enabledPlacementCodes
     * @param list<string> $enabledCompanyIds
     * @param array<string, list<string>> $disabledPlacementsByCompany
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function authorizeAndExecuteConnectionStatusRead(
        InstalledApp $app,
        PlacementMatchContext $ctx,
        array $pairBindings,
        Closure $apiStatusFetcher,
        array $syncIntents = [],
        ?array $localReconciliationPosition = null,
        ?array $seatSnapshot = null,
        string $requestedAction = self::CONNECTION_STATUS_ALLOWED_ACTION,
        ?string $targetOrgId = null,
        ?Closure $postFlightStateProvider = null,
        ?string $permissionsVersion = null,
        bool $f1ReadOnlyProfile = false,
        string $adapterVersion = self::ADAPTER_V1_VERSION,
        string $uiSchemaVersion = self::UI_SCHEMA_VERSION,
        string $transportVersion = self::TRANSPORT_VERSION,
        ?array $enabledPlacementCodes = null,
        array $enabledCompanyIds = [],
        array $disabledPlacementsByCompany = [],
        int $maxApiAgeSeconds = self::CONNECTION_STATUS_DEFAULT_MAX_API_AGE_SECONDS,
        ?DateTimeImmutable $nowUtc = null,
    ): array {
        $authorized = $this->resolveConnectionStatusRead(
            app: $app,
            ctx: $ctx,
            pairBindings: $pairBindings,
            requestedAction: $requestedAction,
            targetOrgId: $targetOrgId,
            seatSnapshot: $seatSnapshot,
            permissionsVersion: $permissionsVersion,
            expectedRoleEpoch: null,
            f1ReadOnlyProfile: $f1ReadOnlyProfile,
            adapterVersion: $adapterVersion,
            uiSchemaVersion: $uiSchemaVersion,
            transportVersion: $transportVersion,
            enabledPlacementCodes: $enabledPlacementCodes,
            enabledCompanyIds: $enabledCompanyIds,
            disabledPlacementsByCompany: $disabledPlacementsByCompany,
        );

        $rawApiResponse = $apiStatusFetcher($authorized);

        // Post-flight check BEFORE inspecting or returning any delayed payload (Z311).
        $effectiveAuthorized = $authorized;
        if ($postFlightStateProvider !== null) {
            $postState = $postFlightStateProvider();
            $effectiveAuthorized = $this->resolveConnectionStatusRead(
                app: $postState['app'],
                ctx: $postState['context'],
                pairBindings: $postState['pair_bindings'],
                requestedAction: self::CONNECTION_STATUS_ALLOWED_ACTION,
                targetOrgId: $targetOrgId,
                seatSnapshot: $postState['seat_snapshot'] ?? $seatSnapshot,
                permissionsVersion: $postState['permissions_version'] ?? null,
                expectedRoleEpoch: $authorized['policy_epoch'],
                f1ReadOnlyProfile: $postState['f1_read_only_profile'] ?? $f1ReadOnlyProfile,
                adapterVersion: $postState['adapter_version'] ?? $adapterVersion,
                uiSchemaVersion: $postState['ui_schema_version'] ?? $uiSchemaVersion,
                transportVersion: $postState['transport_version'] ?? $transportVersion,
                enabledPlacementCodes: $postState['enabled_placement_codes'] ?? $enabledPlacementCodes,
                enabledCompanyIds: $postState['enabled_company_ids'] ?? $enabledCompanyIds,
                disabledPlacementsByCompany: $postState['disabled_placements_by_company'] ?? $disabledPlacementsByCompany,
            );

            if (
                $effectiveAuthorized['company_id'] !== $authorized['company_id']
                || $effectiveAuthorized['installation_id'] !== $authorized['installation_id']
                || $effectiveAuthorized['org_id'] !== $authorized['org_id']
                || $effectiveAuthorized['mapping_version'] !== $authorized['mapping_version']
                || $effectiveAuthorized['assignment_epoch'] !== $authorized['assignment_epoch']
            ) {
                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'aifina.connection_pair_mismatch',
                    detail: 'Connection pair changed during diagnostic fetch; retry diagnostics for the current pair.',
                    context: $this->connectionStatusRefusalContext(
                        permissionsVersion: $effectiveAuthorized['permissions_version'],
                        policyEpoch: $effectiveAuthorized['policy_epoch'],
                        recoveryAction: 'verify_o4_and_retry_diagnostics',
                        existingPairPreserved: true,
                        ownerContact: $effectiveAuthorized['owner_contact'],
                    ),
                    httpStatusOverride: 409,
                );
            }
        }

        $effectiveNow = ($nowUtc ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));
        $permVersion = $effectiveAuthorized['permissions_version'];
        $policyEpoch = $effectiveAuthorized['policy_epoch'];

        $this->assertNoForbiddenSecretKeys($rawApiResponse, $permVersion, $policyEpoch);
        if ($localReconciliationPosition !== null) {
            $this->assertNoForbiddenSecretKeys($localReconciliationPosition, $permVersion, $policyEpoch);
        }

        $warnings = [];
        $api = $this->evaluateApiStatusProbe(
            rawApiResponse: $rawApiResponse,
            authorized: $effectiveAuthorized,
            nowUtc: $effectiveNow,
            maxApiAgeSeconds: max(1, $maxApiAgeSeconds),
            warnings: $warnings,
        );

        $intentSummary = $this->summarizeSyncIntentsForConnectionStatus(
            syncIntents: $syncIntents,
            authorized: $effectiveAuthorized,
            apiProbe: $api,
            warnings: $warnings,
        );

        if (! $effectiveAuthorized['owner_decision_confirmed']) {
            $warnings[] = 'owner_decision_pending';
        }

        $reconciliation = $this->buildReconciliationStatusSummary(
            localReconciliationPosition: $localReconciliationPosition,
            apiLastPosition: $api['last_reconciliation_position'],
            warnings: $warnings,
        );

        $uniqueWarnings = array_values(array_unique($warnings));
        $overallStatus = match (true) {
            $api['status'] === 'unavailable' => 'unavailable',
            $uniqueWarnings !== [] => 'warning',
            default => 'healthy',
        };

        $recoveryAction = $overallStatus === 'healthy'
            ? 'none'
            : ($effectiveAuthorized['owner_decision_confirmed'] ? 'verify_o4_and_retry_diagnostics' : 'contact_owner');

        return [
            'contract_version' => self::CONNECTION_STATUS_CONTRACT_VERSION,
            'kind' => 'connection_status',
            'placement_code' => self::CONNECTION_STATUS_PLACEMENT_CODE,
            'required_capability' => self::CONNECTION_STATUS_REQUIRED_CAPABILITY,
            'permissions_version' => $permVersion,
            'policy_epoch' => $policyEpoch,
            'overall_status' => $overallStatus,
            'warnings' => $uniqueWarnings,
            'recovery_action' => $recoveryAction,
            'return_parent' => self::CONNECTION_STATUS_RETURN_PARENT,
            'pair' => [
                'company_id' => $effectiveAuthorized['company_id'],
                'installation_id' => $effectiveAuthorized['installation_id'],
                'org_id' => $effectiveAuthorized['org_id'],
                'environment' => $effectiveAuthorized['environment'],
                'mapping_version' => $effectiveAuthorized['mapping_version'],
                'mapping_confirmed' => true,
                'assignment_epoch' => $effectiveAuthorized['assignment_epoch'],
                'binding_count' => 1,
                'owner_decision_confirmed' => $effectiveAuthorized['owner_decision_confirmed'],
                'owner_contact' => $effectiveAuthorized['owner_contact'],
            ],
            'seat' => $effectiveAuthorized['seat'],
            'api' => $api,
            'reconciliation' => $reconciliation,
            'intents' => $intentSummary,
            'read_only' => true,
            'allows_rebind' => false,
            'grants_transfer_rights' => false,
            'existing_pair_preserved' => true,
            'fallback_used' => false,
            'effects_created' => 0,
        ];
    }

    /**
     * @param list<array<string, mixed>> $pairBindings
     * @return array{
     *   installation_id: string,
     *   org_id: string,
     *   environment: string,
     *   mapping_version: string,
     *   assignment_epoch: int,
     *   owner_decision_confirmed: bool,
     *   owner_contact: ?string
     * }
     */
    private function validateSingleConfirmedBinding(
        array $pairBindings,
        string $activeCompanyId,
        string $permissionsVersion,
        int $policyEpoch,
    ): array {
        if ($pairBindings === []) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'aifina.connection_pair_missing',
                detail: 'No confirmed pair binding exists for the active company; contact installation owner.',
                context: $this->connectionStatusRefusalContext(
                    permissionsVersion: $permissionsVersion,
                    policyEpoch: $policyEpoch,
                    recoveryAction: 'contact_owner',
                    existingPairPreserved: false,
                    extra: ['binding_count' => 0],
                ),
                httpStatusOverride: 409,
            );
        }

        if (count($pairBindings) !== 1) {
            $ownerContact = null;
            foreach ($pairBindings as $candidate) {
                if (isset($candidate['owner_contact']) && is_string($candidate['owner_contact']) && trim($candidate['owner_contact']) !== '') {
                    $ownerContact = trim($candidate['owner_contact']);
                    break;
                }
            }

            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'aifina.connection_pair_ambiguous',
                detail: 'Multiple pair bindings found for the active company; refusing to guess or rebind automatically.',
                context: $this->connectionStatusRefusalContext(
                    permissionsVersion: $permissionsVersion,
                    policyEpoch: $policyEpoch,
                    recoveryAction: 'contact_owner',
                    existingPairPreserved: true,
                    ownerContact: $ownerContact,
                    extra: ['binding_count' => count($pairBindings)],
                ),
                httpStatusOverride: 409,
            );
        }

        $binding = $pairBindings[0];
        $ownerContact = isset($binding['owner_contact']) && is_string($binding['owner_contact']) && trim($binding['owner_contact']) !== ''
            ? trim($binding['owner_contact'])
            : null;

        if (array_key_exists('pair_count', $binding) && (int) $binding['pair_count'] !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'aifina.connection_pair_ambiguous',
                detail: 'Pair binding reports non-unique pair_count; existing binding is preserved pending owner review.',
                context: $this->connectionStatusRefusalContext(
                    permissionsVersion: $permissionsVersion,
                    policyEpoch: $policyEpoch,
                    recoveryAction: 'contact_owner',
                    existingPairPreserved: true,
                    ownerContact: $ownerContact,
                    extra: ['binding_count' => (int) $binding['pair_count']],
                ),
                httpStatusOverride: 409,
            );
        }

        $bindingCompanyId = isset($binding['company_id']) && is_string($binding['company_id']) ? trim($binding['company_id']) : '';
        if ($bindingCompanyId === '' || ! hash_equals($activeCompanyId, $bindingCompanyId)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'aifina.connection_status_access_denied',
                detail: 'Pair binding does not belong to the active company context.',
                context: $this->connectionStatusRefusalContext(
                    permissionsVersion: $permissionsVersion,
                    policyEpoch: $policyEpoch,
                    recoveryAction: 'contact_admin',
                    existingPairPreserved: true,
                ),
                httpStatusOverride: 403,
            );
        }

        $installationId = isset($binding['installation_id']) && is_string($binding['installation_id']) ? trim($binding['installation_id']) : '';
        $orgId = isset($binding['org_id']) && is_string($binding['org_id']) ? trim($binding['org_id']) : '';
        $environment = isset($binding['environment']) && is_string($binding['environment']) ? trim($binding['environment']) : '';
        $mappingVersion = isset($binding['mapping_version']) && is_string($binding['mapping_version']) ? trim($binding['mapping_version']) : '';
        $assignmentEpoch = $binding['assignment_epoch'] ?? null;
        $mappingConfirmed = ($binding['mapping_confirmed'] ?? false) === true;

        if (
            ! $mappingConfirmed
            || $installationId === ''
            || $orgId === ''
            || $environment === ''
            || $mappingVersion === ''
            || ! is_int($assignmentEpoch)
            || $assignmentEpoch < 1
        ) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'aifina.connection_mapping_unconfirmed',
                detail: 'Mapping confirmation (m3) or pair identity is incomplete; existing binding is preserved pending owner confirmation.',
                context: $this->connectionStatusRefusalContext(
                    permissionsVersion: $permissionsVersion,
                    policyEpoch: $policyEpoch,
                    recoveryAction: 'contact_owner',
                    existingPairPreserved: true,
                    ownerContact: $ownerContact,
                ),
                httpStatusOverride: 409,
            );
        }

        return [
            'installation_id' => $installationId,
            'org_id' => $orgId,
            'environment' => $environment,
            'mapping_version' => $mappingVersion,
            'assignment_epoch' => $assignmentEpoch,
            'owner_decision_confirmed' => ($binding['owner_decision_confirmed'] ?? true) === true,
            'owner_contact' => $ownerContact,
        ];
    }

    /**
     * @param ?array<string, mixed> $seatSnapshot
     * @return array{
     *   status: string,
     *   app_slot: string,
     *   seat_epoch: int,
     *   pool_id: ?string,
     *   owner_matches: ?bool,
     *   consistent: ?bool,
     *   active_count: ?int,
     *   expires_at: ?string
     * }
     */
    private function sanitizeSeatSnapshot(?array $seatSnapshot, int $appSeatEpoch): array
    {
        if ($seatSnapshot === null) {
            return [
                'status' => 'unknown',
                'app_slot' => self::TARIFF_SLOT,
                'seat_epoch' => $appSeatEpoch,
                'pool_id' => null,
                'owner_matches' => null,
                'consistent' => null,
                'active_count' => null,
                'expires_at' => null,
            ];
        }

        $ownerMatches = isset($seatSnapshot['owner_matches']) && is_bool($seatSnapshot['owner_matches'])
            ? $seatSnapshot['owner_matches']
            : null;
        $consistent = isset($seatSnapshot['consistent']) && is_bool($seatSnapshot['consistent'])
            ? $seatSnapshot['consistent']
            : null;
        $explicitStatus = isset($seatSnapshot['status']) && is_string($seatSnapshot['status']) && trim($seatSnapshot['status']) !== ''
            ? trim($seatSnapshot['status'])
            : (($ownerMatches === true && $consistent === true) ? 'active' : 'warning');

        return [
            'status' => $explicitStatus,
            'app_slot' => self::TARIFF_SLOT,
            'seat_epoch' => $appSeatEpoch,
            'pool_id' => isset($seatSnapshot['pool_id']) && is_string($seatSnapshot['pool_id']) && trim($seatSnapshot['pool_id']) !== ''
                ? trim($seatSnapshot['pool_id'])
                : null,
            'owner_matches' => $ownerMatches,
            'consistent' => $consistent,
            'active_count' => isset($seatSnapshot['active_count']) && is_int($seatSnapshot['active_count'])
                ? $seatSnapshot['active_count']
                : null,
            'expires_at' => isset($seatSnapshot['expires_at']) && is_string($seatSnapshot['expires_at']) && trim($seatSnapshot['expires_at']) !== ''
                ? trim($seatSnapshot['expires_at'])
                : null,
        ];
    }

    /**
     * @param array<string, mixed> $rawApiResponse
     * @param array<string, mixed> $authorized
     * @param list<string> $warnings
     * @return array{
     *   status: 'reachable'|'stale'|'unavailable',
     *   reachable: bool,
     *   fresh: bool,
     *   observed_at: ?string,
     *   age_seconds: ?int,
     *   mapping_version: ?string,
     *   org_id: ?string,
     *   installation_id: ?string,
     *   assignment_epoch: ?int,
     *   last_reconciliation_position: ?int,
     *   error_code: ?string,
     *   has_unknown_o4: bool,
     *   unfinished_intent_count: int,
     *   q4_verified: ?bool,
     *   source_warnings: list<string>
     * }
     */
    private function evaluateApiStatusProbe(
        array $rawApiResponse,
        array $authorized,
        DateTimeImmutable $nowUtc,
        int $maxApiAgeSeconds,
        array &$warnings,
    ): array {
        $reachable = ($rawApiResponse['reachable'] ?? false) === true;
        $errorCode = isset($rawApiResponse['error_code']) && is_string($rawApiResponse['error_code']) && trim($rawApiResponse['error_code']) !== ''
            ? trim($rawApiResponse['error_code'])
            : null;
        $observedAt = isset($rawApiResponse['observed_at']) && is_string($rawApiResponse['observed_at']) && trim($rawApiResponse['observed_at']) !== ''
            ? trim($rawApiResponse['observed_at'])
            : null;
        $lastPos = isset($rawApiResponse['last_reconciliation_position']) && is_int($rawApiResponse['last_reconciliation_position']) && $rawApiResponse['last_reconciliation_position'] >= 0
            ? $rawApiResponse['last_reconciliation_position']
            : null;

        $sourceHasUnknownO4 = ($rawApiResponse['has_unknown_o4'] ?? false) === true;
        $rawUnfinishedCount = $rawApiResponse['unfinished_intent_count'] ?? 0;
        $sourceUnfinishedCount = is_int($rawUnfinishedCount) && $rawUnfinishedCount >= 0 ? $rawUnfinishedCount : 0;
        $sourceQ4Verified = array_key_exists('q4_verified', $rawApiResponse) && is_bool($rawApiResponse['q4_verified'])
            ? $rawApiResponse['q4_verified']
            : null;
        $sourceWarnings = $this->extractSourceWarnings($rawApiResponse['warnings'] ?? null);

        if (! $reachable) {
            $warnings[] = 'api_unavailable';

            return [
                'status' => 'unavailable',
                'reachable' => false,
                'fresh' => false,
                'observed_at' => $observedAt,
                'age_seconds' => null,
                'mapping_version' => null,
                'org_id' => null,
                'installation_id' => null,
                'assignment_epoch' => null,
                'last_reconciliation_position' => null,
                'error_code' => $errorCode ?? 'api_unreachable',
                'has_unknown_o4' => $sourceHasUnknownO4,
                'unfinished_intent_count' => $sourceUnfinishedCount,
                'q4_verified' => $sourceQ4Verified,
                'source_warnings' => $sourceWarnings,
            ];
        }

        // Strict single-pair binding check on upstream API response.
        $apiOrgId = isset($rawApiResponse['org_id']) && is_string($rawApiResponse['org_id']) ? trim($rawApiResponse['org_id']) : '';
        $apiInstallId = isset($rawApiResponse['installation_id']) && is_string($rawApiResponse['installation_id']) ? trim($rawApiResponse['installation_id']) : '';
        $apiMapping = isset($rawApiResponse['mapping_version']) && is_string($rawApiResponse['mapping_version']) ? trim($rawApiResponse['mapping_version']) : '';
        $apiEpoch = $rawApiResponse['assignment_epoch'] ?? null;

        if (
            $apiOrgId !== $authorized['org_id']
            || $apiInstallId !== $authorized['installation_id']
            || $apiMapping !== $authorized['mapping_version']
            || ! is_int($apiEpoch)
            || $apiEpoch !== $authorized['assignment_epoch']
        ) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'aifina.connection_pair_mismatch',
                detail: 'Upstream API status response belongs to a different pair, mapping version (m3), or assignment epoch.',
                context: $this->connectionStatusRefusalContext(
                    permissionsVersion: (string) $authorized['permissions_version'],
                    policyEpoch: (int) $authorized['policy_epoch'],
                    recoveryAction: 'verify_o4_and_retry_diagnostics',
                    existingPairPreserved: true,
                    ownerContact: is_string($authorized['owner_contact'] ?? null) ? $authorized['owner_contact'] : null,
                ),
                httpStatusOverride: 409,
            );
        }

        $parsedObservedAt = $observedAt !== null ? $this->parseIsoTimestampUtc($observedAt) : null;
        if ($parsedObservedAt === null) {
            $warnings[] = 'stale_api_response';

            return [
                'status' => 'stale',
                'reachable' => true,
                'fresh' => false,
                'observed_at' => $observedAt,
                'age_seconds' => null,
                'mapping_version' => $apiMapping,
                'org_id' => $apiOrgId,
                'installation_id' => $apiInstallId,
                'assignment_epoch' => $apiEpoch,
                'last_reconciliation_position' => $lastPos,
                'error_code' => 'api_timestamp_invalid',
                'has_unknown_o4' => $sourceHasUnknownO4,
                'unfinished_intent_count' => $sourceUnfinishedCount,
                'q4_verified' => $sourceQ4Verified,
                'source_warnings' => $sourceWarnings,
            ];
        }

        $ageSeconds = $nowUtc->getTimestamp() - $parsedObservedAt->getTimestamp();
        $isFresh = $ageSeconds >= 0 && $ageSeconds <= $maxApiAgeSeconds;
        if (! $isFresh) {
            $warnings[] = 'stale_api_response';
        }

        return [
            'status' => $isFresh ? 'reachable' : 'stale',
            'reachable' => true,
            'fresh' => $isFresh,
            'observed_at' => $parsedObservedAt->format('Y-m-d\TH:i:s\Z'),
            'age_seconds' => $ageSeconds,
            'mapping_version' => $apiMapping,
            'org_id' => $apiOrgId,
            'installation_id' => $apiInstallId,
            'assignment_epoch' => $apiEpoch,
            'last_reconciliation_position' => $lastPos,
            'error_code' => $errorCode,
            'has_unknown_o4' => $sourceHasUnknownO4,
            'unfinished_intent_count' => $sourceUnfinishedCount,
            'q4_verified' => $sourceQ4Verified,
            'source_warnings' => $sourceWarnings,
        ];
    }

    /**
     * Normalizes upstream warning codes from `aifina` (`DEV-C74-01`), rejecting non-identifier strings.
     *
     * @return list<string>
     */
    private function extractSourceWarnings(mixed $rawWarnings): array
    {
        if (! is_array($rawWarnings) || ! array_is_list($rawWarnings)) {
            return [];
        }

        $out = [];
        foreach ($rawWarnings as $entry) {
            if (! is_string($entry)) {
                continue;
            }
            $code = strtolower(trim($entry));
            if ($code === '' || preg_match('/^[a-z0-9][a-z0-9_.-]{0,63}$/D', $code) !== 1) {
                continue;
            }
            $out[] = self::UPSTREAM_WARNING_ALIASES[$code] ?? $code;
        }

        return array_values(array_unique($out));
    }

    /**
     * @param list<array<string, mixed>> $syncIntents
     * @param array<string, mixed> $authorized
     * @param array{
     *   has_unknown_o4: bool,
     *   unfinished_intent_count: int,
     *   q4_verified: ?bool,
     *   source_warnings: list<string>
     * } $apiProbe
     * @param list<string> $warnings
     * @return array{
     *   total_checked: int,
     *   has_unfinished_intent: bool,
     *   unfinished_count: int,
     *   has_unknown_o4: bool,
     *   unknown_o4_count: int,
     *   source_has_unknown_o4: bool,
     *   source_unfinished_count: int,
     *   source_q4_verified: ?bool,
     *   items: list<array{
     *     operation_id: string,
     *     delivery_state: string,
     *     cursor_seq: ?int,
     *     attempt_count: int,
     *     q4_verified: bool,
     *     last_error_code: ?string,
     *     updated_at: ?string
     *   }>
     * }
     */
    private function summarizeSyncIntentsForConnectionStatus(
        array $syncIntents,
        array $authorized,
        array $apiProbe,
        array &$warnings,
    ): array {
        $permVersion = (string) $authorized['permissions_version'];
        $policyEpoch = (int) $authorized['policy_epoch'];
        $companyId = (string) $authorized['company_id'];
        $orgId = (string) $authorized['org_id'];

        $unfinishedCount = 0;
        $unknownO4Count = 0;
        $items = [];

        foreach ($syncIntents as $intent) {
            $this->assertNoForbiddenSecretKeys($intent, $permVersion, $policyEpoch);

            if (array_key_exists('company_id', $intent)) {
                $intentCompany = is_string($intent['company_id']) ? trim($intent['company_id']) : '';
                if ($intentCompany === '' || ! hash_equals($companyId, $intentCompany)) {
                    throw new DomainProblem(
                        category: ProblemCategory::Authorization,
                        errorCode: 'aifina.connection_status_access_denied',
                        detail: 'Sync intent does not belong to the active company pair; refusing cross-company disclosure.',
                        context: $this->connectionStatusRefusalContext($permVersion, $policyEpoch, 'contact_admin', true),
                        httpStatusOverride: 403,
                    );
                }
            }

            if (array_key_exists('org_id', $intent) && $intent['org_id'] !== null) {
                $intentOrg = is_string($intent['org_id']) ? trim($intent['org_id']) : '';
                if ($intentOrg === '' || ! hash_equals($orgId, $intentOrg)) {
                    throw new DomainProblem(
                        category: ProblemCategory::Conflict,
                        errorCode: 'aifina.connection_pair_mismatch',
                        detail: 'Sync intent belongs to a different organization than the confirmed pair.',
                        context: $this->connectionStatusRefusalContext($permVersion, $policyEpoch, 'verify_o4_and_retry_diagnostics', true),
                        httpStatusOverride: 409,
                    );
                }
            }

            $deliveryState = isset($intent['delivery_state']) && is_string($intent['delivery_state'])
                ? trim($intent['delivery_state'])
                : '';
            $q4Verified = ($intent['q4_verified'] ?? false) === true;
            $isUnfinished = in_array($deliveryState, self::UNFINISHED_INTENT_STATES, true);
            $isUnknownO4 = in_array($deliveryState, self::UNKNOWN_O4_INTENT_STATES, true) && ! $q4Verified;

            if ($isUnfinished) {
                ++$unfinishedCount;
            }
            if ($isUnknownO4) {
                ++$unknownO4Count;
            }

            if ($isUnfinished) {
                $items[] = [
                    'operation_id' => isset($intent['operation_id']) && is_string($intent['operation_id']) ? trim($intent['operation_id']) : '',
                    'delivery_state' => $deliveryState,
                    'cursor_seq' => isset($intent['cursor_seq']) && is_int($intent['cursor_seq']) ? $intent['cursor_seq'] : null,
                    'attempt_count' => isset($intent['attempt_count']) && is_int($intent['attempt_count']) ? $intent['attempt_count'] : 0,
                    'q4_verified' => $q4Verified,
                    'last_error_code' => isset($intent['last_error_code']) && is_string($intent['last_error_code']) && trim($intent['last_error_code']) !== ''
                        ? trim($intent['last_error_code'])
                        : null,
                    'updated_at' => isset($intent['updated_at']) && is_string($intent['updated_at']) && trim($intent['updated_at']) !== ''
                        ? trim($intent['updated_at'])
                        : null,
                ];
            }
        }

        // DEV-C74-01: Never drop source o4 / unfinished-intent warnings when local syncIntents is empty or lagging.
        $sourceWarnings = $apiProbe['source_warnings'];
        $sourceHasUnknownO4 = $apiProbe['has_unknown_o4']
            || in_array('unknown_o4_outcome', $sourceWarnings, true);
        $sourceUnfinishedCount = $apiProbe['unfinished_intent_count'];
        $sourceHasUnfinished = $sourceUnfinishedCount > 0
            || $sourceHasUnknownO4
            || in_array('unfinished_sync_intent', $sourceWarnings, true);
        $sourceQ4Verified = $apiProbe['q4_verified'];

        foreach ($sourceWarnings as $sw) {
            $warnings[] = $sw;
        }

        $effectiveUnfinishedCount = max($unfinishedCount, $sourceUnfinishedCount, $sourceHasUnfinished ? 1 : 0);
        $effectiveUnknownO4Count = max($unknownO4Count, $sourceHasUnknownO4 ? max(1, $sourceUnfinishedCount) : 0);

        if ($effectiveUnfinishedCount > 0) {
            $warnings[] = 'unfinished_sync_intent';
        }
        if ($effectiveUnknownO4Count > 0) {
            $warnings[] = 'unknown_o4_outcome';
        }

        return [
            'total_checked' => count($syncIntents),
            'has_unfinished_intent' => $effectiveUnfinishedCount > 0,
            'unfinished_count' => $effectiveUnfinishedCount,
            'has_unknown_o4' => $effectiveUnknownO4Count > 0,
            'unknown_o4_count' => $effectiveUnknownO4Count,
            'source_has_unknown_o4' => $sourceHasUnknownO4,
            'source_unfinished_count' => $sourceUnfinishedCount,
            'source_q4_verified' => $sourceQ4Verified,
            'items' => $items,
        ];
    }

    /**
     * @param ?array<string, mixed> $localReconciliationPosition
     * @param list<string> $warnings
     * @return array{
     *   status: string,
     *   local_cursor_seq: ?int,
     *   api_last_position: ?int,
     *   position_in_sync: ?bool,
     *   last_executed_at: ?string,
     *   diff_gross_minor: ?int
     * }
     */
    private function buildReconciliationStatusSummary(
        ?array $localReconciliationPosition,
        ?int $apiLastPosition,
        array &$warnings,
    ): array {
        if ($localReconciliationPosition === null) {
            $warnings[] = 'reconciliation_position_unknown';

            return [
                'status' => 'unknown',
                'local_cursor_seq' => null,
                'api_last_position' => $apiLastPosition,
                'position_in_sync' => null,
                'last_executed_at' => null,
                'diff_gross_minor' => null,
            ];
        }

        $localCursor = isset($localReconciliationPosition['cursor_seq']) && is_int($localReconciliationPosition['cursor_seq'])
            ? $localReconciliationPosition['cursor_seq']
            : null;
        $status = isset($localReconciliationPosition['status']) && is_string($localReconciliationPosition['status']) && trim($localReconciliationPosition['status']) !== ''
            ? trim($localReconciliationPosition['status'])
            : 'unknown';
        $lastExecutedAt = isset($localReconciliationPosition['executed_at']) && is_string($localReconciliationPosition['executed_at']) && trim($localReconciliationPosition['executed_at']) !== ''
            ? trim($localReconciliationPosition['executed_at'])
            : null;
        $diffGrossMinor = isset($localReconciliationPosition['diff_gross_minor']) && is_int($localReconciliationPosition['diff_gross_minor'])
            ? $localReconciliationPosition['diff_gross_minor']
            : null;

        $inSync = ($localCursor !== null && $apiLastPosition !== null) ? ($localCursor === $apiLastPosition) : null;
        if ($inSync === false) {
            $warnings[] = 'reconciliation_position_lagging';
        }
        if ($status === 'discrepancy_detected') {
            $warnings[] = 'reconciliation_discrepancy';
        }

        return [
            'status' => $status,
            'local_cursor_seq' => $localCursor,
            'api_last_position' => $apiLastPosition,
            'position_in_sync' => $inSync,
            'last_executed_at' => $lastExecutedAt,
            'diff_gross_minor' => $diffGrossMinor,
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    private function assertNoForbiddenSecretKeys(array $payload, string $permissionsVersion, int $policyEpoch): void
    {
        foreach ($payload as $key => $value) {
            if (is_string($key) && in_array(strtolower(trim($key)), self::FORBIDDEN_SECRET_KEYS, true)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'aifina.connection_status_payload_unsafe',
                    detail: sprintf('Diagnostic payload must not contain credential or raw payload field "%s".', $key),
                    context: $this->connectionStatusRefusalContext($permissionsVersion, $policyEpoch, 'contact_admin', true),
                    httpStatusOverride: 422,
                );
            }
            if (is_array($value)) {
                $this->assertNoForbiddenSecretKeys($value, $permissionsVersion, $policyEpoch);
            }
        }
    }

    private function parseIsoTimestampUtc(string $value): ?DateTimeImmutable
    {
        try {
            $dt = new DateTimeImmutable($value);
        } catch (\DateMalformedStringException) {
            return null;
        }

        return $dt->setTimezone(new DateTimeZone('UTC'));
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function connectionStatusRefusalContext(
        string $permissionsVersion,
        int $policyEpoch,
        string $recoveryAction,
        bool $existingPairPreserved,
        ?string $ownerContact = null,
        array $extra = [],
    ): array {
        $context = [
            'placement_code' => self::CONNECTION_STATUS_PLACEMENT_CODE,
            'required_capability' => self::CONNECTION_STATUS_REQUIRED_CAPABILITY,
            'permissions_version' => $permissionsVersion,
            'policy_epoch' => $policyEpoch,
            'recovery_action' => $recoveryAction,
            'return_parent' => self::CONNECTION_STATUS_RETURN_PARENT,
            'existing_pair_preserved' => $existingPairPreserved,
            'allows_rebind' => false,
            'grants_transfer_rights' => false,
            'fallback_used' => false,
            'effects_created' => 0,
        ];
        if ($ownerContact !== null) {
            $context['owner_contact'] = $ownerContact;
        }

        return [...$context, ...$extra];
    }
}
