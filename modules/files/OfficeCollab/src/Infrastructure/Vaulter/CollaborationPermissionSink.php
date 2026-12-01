<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\Vaulter;

use FlexCrm\Modules\OfficeCollab\Application\Revocation\Services\FourVectorPermissionVersionService;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\PermissionScope;
use Vaulter\Drive\Events\Access\EffectivePermissionsChanged;
use Vaulter\Events\DomainEvent;
use Vaulter\Events\EventSink;
use Vaulter\Events\SinkResult;
use Vaulter\Events\SinkWriter;

final readonly class CollaborationPermissionSink implements EventSink
{
    public function __construct(private FourVectorPermissionVersionService $versions) {}

    public function record(DomainEvent $event, SinkWriter $writer): SinkResult
    {
        if (!$event instanceof EffectivePermissionsChanged || $event->tenantId === null || $event->driveId === null) {
            return SinkResult::Skipped;
        }

        // Grant and subtree writes already stage their watermarks via database triggers.
        if ($event->nodeId === null) {
            $this->versions->bump($writer->connection(), $event->tenantId, PermissionScope::forVector('drive', $event->driveId));
        } else {
            $this->versions->publishPendingAfterCommit($writer->connection(), $event->tenantId);
        }

        return SinkResult::Skipped;
    }
}
