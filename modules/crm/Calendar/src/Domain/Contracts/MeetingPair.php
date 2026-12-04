<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Domain\Contracts;

use FlexCrm\Modules\Calendar\Domain\Entities\CalendarEvent;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * S04 outbox-backed replacement for legacy `InTransactionPort` `MeetingPairService`:
 * records `CalendarMeetingChanged` with `subject_ref` inside `Tx1` without any network I/O.
 */
interface MeetingPair
{
    public function publishMeetingChanged(
        CalendarEvent $event,
        string $changeKind,
        OperationContext $ctx,
    ): void;
}
