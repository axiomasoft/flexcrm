<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Placements;

enum PlacementSlot: string
{
    case GlobalNavigation = 'nav.global';
    case EntityCardTab = 'entity.card.tab';
    case EntityCardSidebar = 'entity.card.sidebar';
    case BoardToolbarAction = 'board.toolbar.action';
    case SettingsSection = 'settings.section';
}

enum PlacementSurfaceMode: string
{
    case DeclarativeSdui = 'declarative_sdui';
    case FederatedShellMfe = 'federated_shell_mfe'; // 1st-party sibling MFE (Module Federation / Web Components, shared @flexcrm/ui-kit)
    case SandboxedFrame = 'sandboxed_frame';        // 3rd-party verified_partner apps (strict sandboxed iframe + 60s launch_token)
}

/**
 * Backend-driven UI slot contract (`AppPlacements`) enabling native modules, industry verticals,
 * and future 1st-party separate-DB sibling apps (`iFina` / `aifina`) to render seamlessly under ONE FlexCRM shell.
 */
final readonly class AppPlacementDescriptor
{
    /**
     * @param list<string> $targetEntityTypes Applicable `<domain>.<entity>` keys (empty for global slots)
     */
    public function __construct(
        public string $placementId,
        public PlacementSlot $slot,
        public PlacementSurfaceMode $surfaceMode,
        public string $title,
        public string $requiredTariffSlot,
        public bool $requiresAppSeat,
        public string $requiredPermission,
        public array $targetEntityTypes = [],
        public ?string $dataOperationId = null,
        public ?string $frameLaunchEndpoint = null,
    ) {}
}
