<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Crm\Application\Timeline\Ports;

use FlexCrm\Modules\Crm\Domain\Timeline\TimelineCursor;
use FlexCrm\Modules\Crm\Domain\Timeline\TimelineTarget;
use FlexCrm\Modules\Crm\Domain\Timeline\TimelineVisibility;
use Illuminate\Database\ConnectionInterface;

interface TimelineReaderPort
{
    /**
     * @param non-empty-list<TimelineTarget> $targets
     * @param list<TimelineVisibility> $scopes
     * @param array<string, list<TimelineVisibility>> $targetScopes
     * @return list<array<string, mixed>>
     */
    public function page(ConnectionInterface $db, string $company, array $targets, string $actor, array $scopes, ?TimelineCursor $after, array $targetScopes = []): array;
}
