<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Services;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Audit\Application\Ports\AuditLogRepository;
use FlexCrm\Modules\Audit\Domain\AuditCursor;

final readonly class ZeroGapAuditCursor
{
    public function __construct(private AuditLogRepository $log) {}

    public function poll(ScopeContext $scope, AuditCursor $after, int $limit = 1000): array
    {
        $events = $this->log->poll($scope, $after, $limit);
        $last = $events[count($events) - 1] ?? null;

        return ['events' => $events, 'after' => $last === null ? $after : AuditCursor::after($last)];
    }
}
