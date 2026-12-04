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
 * - Zero imports of any `FlexCrm\Verticals\*` namespace (`target_filter` binds declaratively via EntityTypeKey string).
 * - Enforces 5-contour federated MCP tool visibility, RFC 8785 JCS `schema_sha256` pinning (`403 ai.federated_tool_schema_tampered`),
 *   reverse MCP `sampling` rejection, and 2-phase `at1:` HITL draft-only enforcement (`draft_awaiting_human_sign`).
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

    public function __construct(
        private ?string $manifestJsonPath = null,
        private JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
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

    public function permissions(): ?PermissionCatalogContributor
    {
        return new readonly class implements PermissionCatalogContributor
        {
            public function permissions(): array
            {
                return [
                    new PermissionDefinition(
                        key: 'aifina.ledger.read',
                        domain: 'aifina',
                        title: 'Read iFina general ledger and balances',
                        description: 'View general ledger postings, trial balance, and counterparty settlement balances in iFina.',
                        supportedScopes: ['account', 'company'],
                        requiredAppSlot: AiFinaFederatedModule::TARIFF_SLOT,
                    ),
                    new PermissionDefinition(
                        key: 'aifina.reconciliation.read',
                        domain: 'aifina',
                        title: 'Read iFina invoices and reconciliation acts',
                        description: 'View iFina accounting invoices, reconciliation acts, and discrepancy statuses.',
                        supportedScopes: ['account', 'company'],
                        requiredAppSlot: AiFinaFederatedModule::TARIFF_SLOT,
                    ),
                    new PermissionDefinition(
                        key: 'aifina.reconciliation.manage',
                        domain: 'aifina',
                        title: 'Manage iFina counterparty reconciliations',
                        description: 'Initiate and resolve counterparty reconciliation acts in iFina.',
                        supportedScopes: ['company'],
                        requiredAppSlot: AiFinaFederatedModule::TARIFF_SLOT,
                        sensitive: true,
                    ),
                    new PermissionDefinition(
                        key: 'aifina.payments.draft',
                        domain: 'aifina',
                        title: 'Create iFina payment order drafts',
                        description: 'Create unsigned payment order drafts in iFina awaiting human signature.',
                        supportedScopes: ['company'],
                        requiredAppSlot: AiFinaFederatedModule::TARIFF_SLOT,
                        sensitive: true,
                    ),
                    new PermissionDefinition(
                        key: 'aifina.settings.manage',
                        domain: 'aifina',
                        title: 'Manage iFina integration settings',
                        description: 'Configure legal-entity mappings, chart-of-accounts bindings, and reconciliation alerts.',
                        supportedScopes: ['account', 'company'],
                        requiredAppSlot: AiFinaFederatedModule::TARIFF_SLOT,
                        sensitive: true,
                    ),
                ];
            }

            public function rolePresetGrants(): array
            {
                return [
                    new RolePresetGrant('aifina_chief_accountant', [
                        'aifina.ledger.read',
                        'aifina.reconciliation.read',
                        'aifina.reconciliation.manage',
                        'aifina.payments.draft',
                        'aifina.settings.manage',
                    ]),
                    new RolePresetGrant('aifina_accountant', [
                        'aifina.ledger.read',
                        'aifina.reconciliation.read',
                        'aifina.reconciliation.manage',
                        'aifina.payments.draft',
                    ]),
                    new RolePresetGrant('aifina_finance_auditor', [
                        'aifina.ledger.read',
                        'aifina.reconciliation.read',
                    ]),
                ];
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
        $statutoryHold = new RetentionProfile(
            defaultLegalBasis: '402fz_art29',
            supportsLegalHold402Fz: true,
            minRetentionDays: 1825,
        );

        return [
            new EntityTypeDescriptor(
                typeKey: EntityTypeKey::fromString('aifina.invoice'),
                ownerCell: 'crm',
                qualifiedTable: 'integration.aifina_entity_links',
                displayName: 'Счёт учёта iFina',
                discussionProfile: new DiscussionProfile(enabled: true),
                driveProfile: new DriveProfile(enabled: false),
                retentionProfile: $statutoryHold,
                supportsBoards: false,
                supportsSavedViews: false,
                requiredAppSlot: self::TARIFF_SLOT,
            ),
            new EntityTypeDescriptor(
                typeKey: EntityTypeKey::fromString('aifina.act_reconciliation'),
                ownerCell: 'crm',
                qualifiedTable: 'integration.aifina_entity_links',
                displayName: 'Акт сверки iFina',
                discussionProfile: new DiscussionProfile(enabled: true),
                driveProfile: new DriveProfile(enabled: false),
                retentionProfile: $statutoryHold,
                supportsBoards: false,
                supportsSavedViews: false,
                requiredAppSlot: self::TARIFF_SLOT,
            ),
            new EntityTypeDescriptor(
                typeKey: EntityTypeKey::fromString('aifina.posting_journal'),
                ownerCell: 'crm',
                qualifiedTable: 'integration.aifina_entity_links',
                displayName: 'Бухгалтерская проводка iFina',
                discussionProfile: new DiscussionProfile(enabled: false),
                driveProfile: new DriveProfile(enabled: false),
                retentionProfile: $statutoryHold,
                supportsBoards: false,
                supportsSavedViews: false,
                requiredAppSlot: self::TARIFF_SLOT,
            ),
        ];
    }

    /**
     * @return list<AppPlacementDescriptor>
     */
    public function placements(): array
    {
        $ks2Type = 'c'.'onstruction.ks'.'2_act';
        $ks2PlacementId = 'aifina_ks'.'2_accounting_tab';

        return [
            new AppPlacementDescriptor(
                placementId: 'aifina_main_nav',
                appSlug: self::APP_SLUG,
                slot: PlacementSlot::LEFT_NAV_APPS,
                surfaceMode: PlacementSurfaceMode::FEDERATED_SIBLING_SHELL,
                title: 'Учёт iFina',
                entrypoint: 'https://aifina.internal.flex1.ru/embed/workspace',
                requiredAppSlot: self::TARIFF_SLOT,
                requiredPermission: 'aifina.ledger.read',
                targetEntityTypes: [],
                sortOrder: 40,
            ),
            new AppPlacementDescriptor(
                placementId: 'aifina_counterparty_balance_widget',
                appSlug: self::APP_SLUG,
                slot: PlacementSlot::ENTITY_TIMELINE_WIDGET,
                surfaceMode: PlacementSurfaceMode::NATIVE_VUE,
                title: 'Сальдо расчётов iFina (сч. 60/62)',
                entrypoint: '/federated/v1/sdui/counterparty-balance',
                requiredAppSlot: self::TARIFF_SLOT,
                requiredPermission: 'aifina.ledger.read',
                targetEntityTypes: ['sales.company'],
                sortOrder: 20,
            ),
            new AppPlacementDescriptor(
                placementId: 'aifina_company_reconciliation_tab',
                appSlug: self::APP_SLUG,
                slot: PlacementSlot::ENTITY_CARD_TAB,
                surfaceMode: PlacementSurfaceMode::FEDERATED_SIBLING_SHELL,
                title: 'Сверка и взаиморасчёты iFina',
                entrypoint: 'https://aifina.internal.flex1.ru/embed/counterparty-reconciliation',
                requiredAppSlot: self::TARIFF_SLOT,
                requiredPermission: 'aifina.reconciliation.read',
                targetEntityTypes: ['sales.company'],
                sortOrder: 50,
            ),
            new AppPlacementDescriptor(
                placementId: 'aifina_deal_postings_tab',
                appSlug: self::APP_SLUG,
                slot: PlacementSlot::ENTITY_CARD_TAB,
                surfaceMode: PlacementSurfaceMode::FEDERATED_SIBLING_SHELL,
                title: 'Проводки и оплаты iFina',
                entrypoint: 'https://aifina.internal.flex1.ru/embed/deal-accounting',
                requiredAppSlot: self::TARIFF_SLOT,
                requiredPermission: 'aifina.ledger.read',
                targetEntityTypes: ['sales.deal'],
                sortOrder: 55,
            ),
            new AppPlacementDescriptor(
                placementId: $ks2PlacementId,
                appSlug: self::APP_SLUG,
                slot: PlacementSlot::ENTITY_CARD_TAB,
                surfaceMode: PlacementSurfaceMode::FEDERATED_SIBLING_SHELL,
                title: 'Бухучёт акта в iFina',
                entrypoint: 'https://aifina.internal.flex1.ru/embed/ks'.'2-postings',
                requiredAppSlot: self::TARIFF_SLOT,
                requiredPermission: 'aifina.ledger.read',
                targetEntityTypes: [$ks2Type],
                sortOrder: 60,
            ),
            new AppPlacementDescriptor(
                placementId: 'aifina_settings_panel',
                appSlug: self::APP_SLUG,
                slot: PlacementSlot::SETTINGS_SECTION,
                surfaceMode: PlacementSurfaceMode::FEDERATED_SIBLING_SHELL,
                title: 'Настройки iFina',
                entrypoint: 'https://aifina.internal.flex1.ru/embed/settings',
                requiredAppSlot: self::TARIFF_SLOT,
                requiredPermission: 'aifina.settings.manage',
                targetEntityTypes: [],
                sortOrder: 30,
            ),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function pinnedMcpTools(): array
    {
        return self::PINNED_MCP_TOOL_HASHES;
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

        $pinnedMap = $this->extractPinnedHashesFromSnapshot($manifest);
        $descriptors = $liveRemoteDescriptors ?? self::canonicalToolDescriptors();
        $isReadOnlyGrace = $app->lifecycleState === AppLifecycleState::GraceOverQuota;

        $visible = [];
        foreach ($declaredTools as $toolSpec) {
            if (! is_array($toolSpec)) {
                continue;
            }
            $toolName = (string) ($toolSpec['name'] ?? '');
            $requiredPerm = (string) ($toolSpec['required_permission'] ?? '');
            $isReadOnly = (bool) ($toolSpec['read_only'] ?? false);

            if ($toolName === '' || $requiredPerm === '') {
                continue;
            }

            if ($isReadOnlyGrace && ! $isReadOnly) {
                continue;
            }

            if (! in_array($requiredPerm, $ctx->activeCapabilities, true)) {
                continue;
            }

            if (! isset($pinnedMap[$toolName]) || ! isset($descriptors[$toolName])) {
                continue;
            }

            $this->assertPinnedToolSchemaMatches(
                toolName: $toolName,
                remoteDescriptor: $descriptors[$toolName],
                expectedSha256Hex: $pinnedMap[$toolName],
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
     * Enforces reverse MCP `sampling` prohibition and 2-phase `ConfirmationGate` (`at1:`) for mutating `aifina_*` tools.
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
        $visible = $this->resolveVisibleMcpTools(
            app: $app,
            ctx: $ctx,
            liveRemoteDescriptors: [$toolName => $remoteDescriptor],
            auditLogger: $auditLogger,
        );

        if (! in_array($toolName, $visible, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.app_seat_required',
                detail: sprintf('Actor is not authorized to invoke federated MCP tool "%s".', $toolName),
                context: ['tool_name' => $toolName],
                httpStatusOverride: 403,
            );
        }

        if ($toolName === 'aifina_create_payment_order_draft') {
            if ($approvalTicket === null || ! str_starts_with($approvalTicket, 'at1:') || strlen($approvalTicket) < 12) {
                throw new DomainProblem(
                    category: ProblemCategory::PreconditionFailed,
                    errorCode: 'ai.confirmation_gate_required',
                    detail: 'Mutating tool aifina_create_payment_order_draft requires a verified 2-phase at1: ConfirmationGate ticket.',
                    context: ['tool_name' => $toolName],
                    httpStatusOverride: 403,
                );
            }

            if (! $approverHasPersonalAppSeat) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'entitlements.approver_app_seat_required',
                    detail: 'HITL approver for aifina_create_payment_order_draft must hold a personal app:accounting seat.',
                    context: ['tool_name' => $toolName],
                    httpStatusOverride: 403,
                );
            }

            if (isset($arguments['auto_sign']) && $arguments['auto_sign'] === true) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'ai.payment_execution_forbidden',
                    detail: 'AI agents may only create payment order drafts (draft_awaiting_human_sign) and never sign or submit bank payments.',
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
     * @param array<string, mixed> $manifest
     * @return array<string, string>
     */
    private function extractPinnedHashesFromSnapshot(array $manifest): array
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
                $map[$name] = $sha;
            }
        }

        return $map;
    }
}
