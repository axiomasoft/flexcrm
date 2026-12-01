<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Infrastructure\Eloquent;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Outbox\Writer\OutboxWriter;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use LogicException;

final readonly class AttendanceEvents
{
    public function __construct(private OutboxWriter $outbox = new OutboxWriter(rejectFloats: true)) {}

    public function emit(Connection $db, ScopeContext $scope, string $type, string $id, string $entity, ?string $user = null): void
    {
        $company = $scope->scopeId ?? throw new LogicException('Attendance events require a company.');
        $actor = $scope->actorId;
        $eventId = (string) Str::uuid7();
        $envelope = $this->outbox->buildEnvelope(
            $eventId, $type, 'crm', 'intra_account', $scope->accountId, $company, 'company', $company,
            $actor === null ? 'system' : 'human', $actor, $scope->activeRoleId, $type.':'.$eventId, 1, 1, null,
            ['company_id' => $company, $entity.'_id' => $id] + ($user === null ? [] : ['user_id' => $user]),
        );
        if ($this->outbox->write($db, $envelope, ['events_audit'])->eventId !== $eventId) {
            throw new LogicException('Attendance event receipt did not match.');
        }
    }
}
