<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications;

use FlexCrm\Modules\Notifications\Application\Actions\{
    DispatchNotificationBatchAction,
    MarkNotificationsReadAction,
    UpdateEntityMuteAction,
    UpdateQuietHoursAction,
};
use FlexCrm\Modules\Notifications\Application\Queries\{
    GetEntitySubscriptionQuery,
    ListInboxNotificationsQuery,
};
use FlexCrm\Modules\Notifications\Domain\NotificationsPermissionCatalogContributor;
use FlexCrm\Modules\Notifications\Infrastructure\NotificationsServiceProvider;
use FlexCrm\Modules\Notifications\Infrastructure\Outbox\CommsEventConsumer;
use FlexCMS\Sdk\Events\ConsumerRegistration;
use FlexCrm\Sdk\CellModuleManifest;

final readonly class NotificationsModuleManifest implements CellModuleManifest
{
    public function moduleSlug(): string
    {
        return 'notifications';
    }

    public function cellId(): string
    {
        return 'messenger';
    }

    public function composerPackage(): string
    {
        return 'flexcrm/mod-notifications';
    }

    public function ownedSchemas(): array
    {
        return ['notifications'];
    }

    public function operationClasses(): array
    {
        return [
            ListInboxNotificationsQuery::class,
            GetEntitySubscriptionQuery::class,
            MarkNotificationsReadAction::class,
            UpdateEntityMuteAction::class,
            UpdateQuietHoursAction::class,
            DispatchNotificationBatchAction::class,
        ];
    }

    /** The browser operations use the cell's verified MessengerAdmissionProof. */
    public static function preferenceRoutes(): array
    {
        return [
            ['GET', '/preferences', 'preferences'],
            ['PUT', '/preferences', 'updatePreferences'],
            ['POST', '/preferences/preview', 'previewPreferences'],
            ['POST', '/preferences/test', 'testPreferences'],
            ['GET', '/preferences/tests/{operationId}', 'testStatus'],
        ];
    }

    public function eventConsumers(): array
    {
        return [
            new ConsumerRegistration('notifications.revocation_projector', 'org.user.deactivated.v1', CommsEventConsumer::class, 50, true),
        ];
    }

    public function serviceProviderClass(): ?string
    {
        return NotificationsServiceProvider::class;
    }

    public function entityTypeContributors(): array
    {
        return [];
    }

    public function permissionCatalogContributors(): array
    {
        return [NotificationsPermissionCatalogContributor::class];
    }

    public function settingsContributors(): array
    {
        return [];
    }

    public function placements(): array
    {
        return [];
    }

    public function homeApp(): ?string { return $this->cellId(); }
    public function slotContributions(): array { return []; }
    public function adminAssets(): array { return []; }
}
