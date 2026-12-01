<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure;

use FlexCrm\Modules\Feed\Application\Ports\FeedIdGenerator;
use Ramsey\Uuid\Uuid;

final class UuidV7Generator implements FeedIdGenerator
{
    public function nextId(): string
    {
        return Uuid::uuid7()->toString();
    }
}
