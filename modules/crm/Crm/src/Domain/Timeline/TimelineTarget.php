<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Crm\Domain\Timeline;

use FlexCrm\Modules\Crm\Domain\Relation\RelationEndpoint;

final readonly class TimelineTarget
{
    public function __construct(public string $type, public string $id, public bool $primary = false)
    {
        new RelationEndpoint($type, $id);
    }
}
