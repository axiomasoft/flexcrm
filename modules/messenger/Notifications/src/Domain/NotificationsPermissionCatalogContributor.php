<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Domain;

use FlexCrm\Sdk\Access\PermissionScopes;
use Flex\Sdk\Access\PermissionCatalogContributor;
use Flex\Sdk\Access\PermissionDefinition;
use Flex\Sdk\Access\RolePresetGrant;

final readonly class NotificationsPermissionCatalogContributor implements PermissionCatalogContributor
{
    public function permissions(): array
    {
        return [
            new PermissionDefinition('notifications.inbox.view', 'notifications', 'View notifications inbox', 'View inbox notifications and unread counters.', supportedScopes: PermissionScopes::WORKSPACE),
            new PermissionDefinition('notifications.inbox.manage', 'notifications', 'Manage notifications inbox', 'Mark inbox notifications as read.', supportedScopes: PermissionScopes::WORKSPACE),
            new PermissionDefinition('notifications.subscription.view', 'notifications', 'View entity subscriptions', 'Inspect notification subscription and mute status on entities.', supportedScopes: PermissionScopes::WORKSPACE),
            new PermissionDefinition('notifications.subscription.manage', 'notifications', 'Manage entity subscriptions', 'Mute, unmute or unsubscribe from entity discussion notifications.', supportedScopes: PermissionScopes::WORKSPACE),
            new PermissionDefinition('notifications.preferences.manage', 'notifications', 'Manage notification preferences', 'Configure personal digest and quiet hours settings.', supportedScopes: PermissionScopes::WORKSPACE),
        ];
    }

    public function rolePresetGrants(): array
    {
        return [
            new RolePresetGrant('member', [
                'notifications.inbox.view',
                'notifications.inbox.manage',
                'notifications.subscription.view',
                'notifications.subscription.manage',
                'notifications.preferences.manage',
            ], assignByDefault: true),
        ];
    }
}
