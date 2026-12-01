<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\SocKit;

use FlexCrm\Modules\Feed\Contracts\FeedUuid;
use SocKit\Operations\Contracts\OutboxResourceGuard;
use SocKit\Operations\Data\{OutboxRecord, ResourceContext};
use SocKit\Support\Enums\ResourceKind;

final class FlexCrmOutboxResourceGuard implements OutboxResourceGuard
{
    public function allows(OutboxRecord $record, ResourceContext $current): bool
    {
        $event = $record->event;
        $resource = $record->resource;
        if ($event->panel->value !== FeedPanelProvider::ID
            || !$event->panel->equals($resource->panel)
            || !$event->surface->equals($current->surface->ref)
            || !$event->sourceInstallation->equals($current->handle->actor->installation)
            || !FeedUuid::isCanonicalLower($resource->id)) {
            return false;
        }

        // The relay also invokes the enabled module's owner guard for resource and revision checks.
        return match ($resource->kind) {
            ResourceKind::Post => $record->key === 'post'
                && (str_starts_with($event->eventType, 'posts.') || str_starts_with($event->eventType, 'reactions.')),
            ResourceKind::Group => $record->key === 'group' && str_starts_with($event->eventType, 'groups.'),
            ResourceKind::Reaction => $record->key === 'reaction' && str_starts_with($event->eventType, 'reactions.'),
            default => false,
        };
    }
}
