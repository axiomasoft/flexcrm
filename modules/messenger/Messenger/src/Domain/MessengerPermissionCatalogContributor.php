<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Domain;

use FlexCrm\Sdk\Access\PermissionScopes;
use Flex\Sdk\Access\PermissionCatalogContributor;
use Flex\Sdk\Access\PermissionDefinition;
use Flex\Sdk\Access\RolePresetGrant;

final readonly class MessengerPermissionCatalogContributor implements PermissionCatalogContributor
{
    public function permissions(): array
    {
        return [
            new PermissionDefinition('messenger.channel.read', 'messenger', 'Read messenger channels and messages', 'Read channels, threads, unread counts and mark channels as read.', supportedScopes: PermissionScopes::WORKSPACE),
            new PermissionDefinition('messenger.channel.search', 'messenger', 'Search messenger messages', 'Search messages within permitted channels and entity discussions.', supportedScopes: PermissionScopes::WORKSPACE),
            new PermissionDefinition('messenger.message.post_internal', 'messenger', 'Post internal team messages', 'Send internal team messages and polls in accessible channels.', supportedScopes: PermissionScopes::WORKSPACE),
            new PermissionDefinition('messenger.message.whisper', 'messenger', 'Post internal whisper notes', 'Post strictly internal whisper notes on omnichannel bindings.', supportedScopes: PermissionScopes::WORKSPACE),
            new PermissionDefinition('messenger.message.react', 'messenger', 'React to messenger messages', 'Toggle emoji reactions on accessible messages.', supportedScopes: PermissionScopes::WORKSPACE),
            new PermissionDefinition('messenger.channel.create', 'messenger', 'Create messenger channels', 'Create ordinary channels and open direct conversations.', supportedScopes: PermissionScopes::WORKSPACE),
            new PermissionDefinition('messenger.channel.membership', 'messenger', 'Manage channel membership', 'Manage channel members within the channel role and project boundary.', supportedScopes: PermissionScopes::WORKSPACE),
            new PermissionDefinition('messenger.message.edit', 'messenger', 'Edit messenger messages', 'Edit permitted messages with the current message revision.', supportedScopes: PermissionScopes::WORKSPACE),
            new PermissionDefinition('messenger.message.delete', 'messenger', 'Delete messenger messages', 'Delete permitted messages with the current message revision.', supportedScopes: PermissionScopes::WORKSPACE),
            new PermissionDefinition('messenger.message.attach', 'messenger', 'Attach files to messages', 'Bind scanned Vaulter attachments to messages.', supportedScopes: PermissionScopes::WORKSPACE),
            new PermissionDefinition('messenger.omnichannel.reply_external', 'messenger', 'Send external omnichannel replies', 'Queue external customer-facing replies through omnichannel bindings.', supportedScopes: PermissionScopes::WORKSPACE, sensitive: true),
        ];
    }

    public function rolePresetGrants(): array
    {
        return [
            new RolePresetGrant('member', [
                'messenger.channel.read',
                'messenger.channel.search',
                'messenger.message.post_internal',
                'messenger.message.whisper',
                'messenger.message.react',
                'messenger.channel.create',
                'messenger.channel.membership',
                'messenger.message.edit',
                'messenger.message.delete',
                'messenger.message.attach',
            ], assignByDefault: true),
            new RolePresetGrant('manager', [
                'messenger.channel.read',
                'messenger.channel.search',
                'messenger.message.post_internal',
                'messenger.message.whisper',
                'messenger.message.react',
                'messenger.channel.create',
                'messenger.channel.membership',
                'messenger.message.edit',
                'messenger.message.delete',
                'messenger.message.attach',
                'messenger.omnichannel.reply_external',
            ]),
        ];
    }
}
