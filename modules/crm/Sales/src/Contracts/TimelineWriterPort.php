<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Contracts;

use FlexCrm\Modules\Sales\Domain\Timeline\TimelineCursor;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineTarget;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineVisibility;
use Illuminate\Database\ConnectionInterface;

interface TimelineWriterPort
{
    /** Append in the caller's verified company transaction. Delivery replay returns the original identifier. */
    public function append(ConnectionInterface $db, TimelineEntryDto $entry): TimelineCursor;

    /** @param list<TimelineVisibility> $scopes */
    public function editNote(ConnectionInterface $db, string $company, TimelineTarget $target, string $id, string $actor, array $scopes, string $body): void;

    /** @param list<TimelineVisibility> $scopes */
    public function hide(ConnectionInterface $db, string $company, TimelineTarget $target, string $id, string $actor, array $scopes, string $reason): void;
}
