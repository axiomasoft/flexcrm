<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Chatom\Spaces;

use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Space;

final class MessengerSpaceProvider extends ChatSpaceProvider
{
    public function space(Space $space): Space
    {
        // Chatom reserves this ID for its application-wide audit and schema registry.
        return $space->id('default')
            ->tablePrefix('chatom_msg')
            ->feature('threads')
            // Host metadata-only notifications reauthorize history; raw shared messages cannot.
            ->driver('broadcast', 'null')
            ->channelTypes(['direct', 'company_direct', 'group_dm', 'team_public', 'team_private', 'announcement']);
    }
}
