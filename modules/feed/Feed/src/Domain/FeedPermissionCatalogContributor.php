<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Domain;

use FlexCrm\Sdk\Access\PermissionScopes;
use Flex\Sdk\Access\PermissionCatalogContributor;
use Flex\Sdk\Access\PermissionDefinition;
use Flex\Sdk\Access\RolePresetGrant;

final readonly class FeedPermissionCatalogContributor implements PermissionCatalogContributor
{
    public function permissions(): array
    {
        return [
            new PermissionDefinition('feed.post.view', 'feed', 'View feed posts', 'View posts, announcements and polls in accessible feed scopes.', supportedScopes: PermissionScopes::WORKSPACE),
            new PermissionDefinition('feed.post.create', 'feed', 'Create feed posts and polls', 'Publish posts and polls in feed groups and streams.', supportedScopes: PermissionScopes::WORKSPACE),
            new PermissionDefinition('feed.post.publish_company', 'feed', 'Publish company announcements', 'Publish company-wide announcements and inspect acknowledgement reports.', supportedScopes: PermissionScopes::WORKSPACE),
            new PermissionDefinition('feed.post.acknowledge', 'feed', 'Acknowledge announcements', 'Confirm reading mandatory company announcements.', supportedScopes: PermissionScopes::WORKSPACE),
            new PermissionDefinition('feed.post.vote', 'feed', 'Vote in feed polls', 'Submit a vote in accessible feed polls.', supportedScopes: PermissionScopes::WORKSPACE),
            new PermissionDefinition('feed.group.view', 'feed', 'View feed groups', 'List and view feed groups within permitted company scopes.', supportedScopes: PermissionScopes::WORKSPACE),
            new PermissionDefinition('feed.group.create', 'feed', 'Create feed groups', 'Create new feed groups subject to plan limits.', supportedScopes: PermissionScopes::WORKSPACE),
            new PermissionDefinition('feed.group.manage', 'feed', 'Manage feed groups', 'Add or remove members in feed groups.', supportedScopes: PermissionScopes::WORKSPACE),
        ];
    }

    public function rolePresetGrants(): array
    {
        return [
            new RolePresetGrant('member', [
                'feed.post.view',
                'feed.post.create',
                'feed.post.acknowledge',
                'feed.post.vote',
                'feed.group.view',
                'feed.group.create',
            ], assignByDefault: true),
            new RolePresetGrant('manager', [
                'feed.post.view',
                'feed.post.create',
                'feed.post.publish_company',
                'feed.post.acknowledge',
                'feed.post.vote',
                'feed.group.view',
                'feed.group.create',
                'feed.group.manage',
            ]),
        ];
    }
}
