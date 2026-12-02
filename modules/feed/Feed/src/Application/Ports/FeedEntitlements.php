<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Ports;

use FlexCrm\Modules\Feed\Domain\FeedAccess;

interface FeedEntitlements
{
    public function requireFeature(FeedAccess $access, string $feature): void;

    public function limit(FeedAccess $access, string $metric): ?string;
}
