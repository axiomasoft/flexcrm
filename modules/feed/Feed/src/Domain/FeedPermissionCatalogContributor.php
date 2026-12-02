<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Domain;

use FlexCrm\Sdk\Access\PermissionCatalogContributor;
use FlexCrm\Sdk\Access\PermissionDefinition;
use FlexCrm\Sdk\Access\RolePresetGrant;

final readonly class FeedPermissionCatalogContributor implements PermissionCatalogContributor
{
    public function permissions(): array
    {
        return [
            new PermissionDefinition('feed.post.view', 'feed', 'View feed posts', 'View posts, announcements and polls in accessible feed scopes.'),
            new PermissionDefinition('feed.post.create', 'feed', 'Create feed posts and polls', 'Publish posts and polls in feed groups and streams.'),
            new PermissionDefinition('feed.post.publish_company', 'feed', 'Publish company announcements', 'Publish company-wide announcements and inspect acknowledgement reports.'),
            new PermissionDefinition('feed.post.acknowledge', 'feed', 'Acknowledge announcements', 'Confirm reading mandatory company announcements.'),
            new PermissionDefinition('feed.post.vote', 'feed', 'Vote in feed polls', 'Submit a vote in accessible feed polls.'),
            new PermissionDefinition('feed.group.view', 'feed', 'View feed groups', 'List and view feed groups within permitted company scopes.'),
            new PermissionDefinition('feed.group.create', 'feed', 'Create feed groups', 'Create new feed groups subject to plan limits.'),
            new PermissionDefinition('feed.group.manage', 'feed', 'Manage feed groups', 'Add or remove members in feed groups.'),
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
