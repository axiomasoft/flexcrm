<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Chatom\Spaces;

use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Space;

final class OmnichannelSpaceProvider extends ChatSpaceProvider
{
    public function space(Space $space): Space
    {
        return $space->id('omnichannel')
            ->tablePrefix('chatom_omni')
            ->withoutMembers()
            ->feature('extension_child_storage', false)
            ->channelType('omnichannel')
            ->channelTypes(['omnichannel']);
    }
}
