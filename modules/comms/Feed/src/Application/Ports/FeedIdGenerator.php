<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Ports;

interface FeedIdGenerator
{
    public function nextId(): string;
}
