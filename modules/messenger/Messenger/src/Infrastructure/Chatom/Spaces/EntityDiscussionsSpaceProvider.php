<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Chatom\Spaces;

use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Space;

final class EntityDiscussionsSpaceProvider extends ChatSpaceProvider
{
    public function space(Space $space): Space
    {
        return $space->id('entity_discussions')
            ->tablePrefix('chatom_ent')
            ->withoutMembers()
            ->feature('extension_child_storage', false)
            ->channelType('entity_bound')
            ->channelTypes(['entity_bound']);
    }
}
