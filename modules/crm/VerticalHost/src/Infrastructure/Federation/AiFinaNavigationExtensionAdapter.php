<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\Federation;

use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\Organization\Contracts\ShellNavigationExtensionPort;
use FlexCrm\Modules\VerticalHost\Domain\Entities\InstalledApp;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\PlacementMatchContext;

/**
 * Projects the authorized C25 iFina main navigation placement (`aifina_main_nav`) into
 * Organization's `ShellBootstrapController` without duplicating it into `top_menu`,
 * exposing closed F1 placements, or emitting accounting commands.
 */
final readonly class AiFinaNavigationExtensionAdapter implements ShellNavigationExtensionPort
{
    public const string MAIN_NAV_PLACEMENT_CODE = 'aifina_main_nav';
    public const string MAIN_NAV_ROUTE = '/vertical/aifina';
    public const string MAIN_NAV_TITLE = 'Бухгалтерия';
    public const string MAIN_NAV_ICON = 'landmark-ledger';

    /**
     * @param \Closure(AccessProof): ?array{
     *     app: InstalledApp,
     *     context: PlacementMatchContext,
     *     adapter_version?: string,
     *     ui_schema_version?: string,
     *     transport_version?: string,
     *     enabled_company_ids?: list<string>,
     *     disabled_placements_by_company?: array<string, list<string>>,
     *     enabled_placement_codes?: list<string>,
     *     f1_read_only_profile?: bool
     * } $snapshotProvider Reads live installation, seat, entitlement, and version state on every bootstrap read.
     */
    public function __construct(
        private \Closure $snapshotProvider,
        private AiFinaFederatedModule $federatedModule = new AiFinaFederatedModule(),
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function navigationEntries(AccessProof $proof): array
    {
        try {
            $snapshot = ($this->snapshotProvider)($proof);
        } catch (\Throwable) {
            return [];
        }

        if (!is_array($snapshot)) {
            return [];
        }

        $app = $snapshot['app'];
        $ctx = $snapshot['context'];

        // Proof must match snapshot account, actor, and active company strictly (zero cross-scope reuse).
        if (
            $ctx->accountId !== $proof->accountId()
            || $ctx->actorUserId !== $proof->actorId()
            || $ctx->activeCompanyId !== $proof->companyId()
        ) {
            return [];
        }

        $adapterVersion = $snapshot['adapter_version'] ?? AiFinaFederatedModule::ADAPTER_V1_VERSION;
        $uiSchemaVersion = $snapshot['ui_schema_version'] ?? AiFinaFederatedModule::UI_SCHEMA_VERSION;
        $transportVersion = $snapshot['transport_version'] ?? AiFinaFederatedModule::TRANSPORT_VERSION;

        $navContext = new PlacementMatchContext(
            accountId: $ctx->accountId,
            actorUserId: $ctx->actorUserId,
            activeCompanyId: $ctx->activeCompanyId,
            slot: 'navigation.sidebar.item',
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

        $descriptors = $this->federatedModule->resolveInstalledPlacements(
            app: $app,
            ctx: $navContext,
            f1ReadOnlyProfile: $snapshot['f1_read_only_profile'] ?? true,
            adapterVersion: $adapterVersion,
            uiSchemaVersion: $uiSchemaVersion,
            transportVersion: $transportVersion,
            enabledPlacementCodes: $snapshot['enabled_placement_codes'] ?? AiFinaFederatedModule::F1_ENABLED_PLACEMENT_CODES,
            enabledCompanyIds: $snapshot['enabled_company_ids'] ?? [],
            disabledPlacementsByCompany: $snapshot['disabled_placements_by_company'] ?? [],
        );

        $mainNav = [];
        foreach ($descriptors as $descriptor) {
            if ($descriptor->placementId === self::MAIN_NAV_PLACEMENT_CODE) {
                $mainNav[] = $descriptor;
            }
        }

        // Fail closed on zero or ambiguous matches; never fall back to reconciliation or another route.
        if (count($mainNav) !== 1) {
            return [];
        }

        return [
            [
                'id' => self::MAIN_NAV_PLACEMENT_CODE,
                'type' => 'item',
                'section_group' => 'secondary',
                'title' => self::MAIN_NAV_TITLE,
                'icon' => self::MAIN_NAV_ICON,
                'route' => self::MAIN_NAV_ROUTE,
                'compatibility' => [
                    'manifest_schema_version' => AiFinaFederatedModule::MANIFEST_SCHEMA_VERSION,
                    'adapter_version' => $adapterVersion,
                    'ui_schema_version' => $uiSchemaVersion,
                    'transport_version' => $transportVersion,
                ],
            ],
        ];
    }
}
