<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Application\Services;

use FlexChassis\Kernel\Database\InTransactionPort;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Calendar\Contracts\MeetingActivityStore;
use FlexCrm\Modules\Calendar\Contracts\MeetingPairPort;
use FlexCrm\Modules\Calendar\Domain\CalendarProblem;
use Illuminate\Database\Connection;
use LogicException;

final readonly class MeetingPairService
{
    public function __construct(private MeetingPairPort $pairs, private MeetingActivityStore $activities) {}

    public function lockEvent(Connection $db, string $eventId): object
    {
        if ($db->transactionLevel() !== 1) {
            throw new LogicException('Meeting pairing requires a root tenant transaction.');
        }

        return $this->pairs->lock($db, $eventId);
    }

    #[InTransactionPort('Update a linked calendar event and CRM meeting atomically.')]
    public function sync(Connection $db, ScopeContext $scope, string $eventId, ?string $dealId): void
    {
        $event = $this->lockEvent($db, $eventId);
        $company = $scope->scopeId ?? throw CalendarProblem::denied();
        $actor = $scope->actorId ?? throw CalendarProblem::denied();
        if ($company !== $event->company_id) {
            throw new CalendarProblem('cross_company_pairing_forbidden', 422, 'The meeting belongs to a different company.');
        }
        $id = $this->activities->sync($db, $company, $actor, $event, $dealId, $dealId !== null);
        $this->pairs->link($db, $company, $eventId, $id);
    }
}
