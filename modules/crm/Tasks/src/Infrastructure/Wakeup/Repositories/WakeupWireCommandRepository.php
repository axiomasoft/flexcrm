<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Wakeup\Repositories;

use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Server\WireCommandStore;
use FlexChassis\Wire\Server\WireReplayRace;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\Organization\Application\Ports\OrgDirectoryRepositoryPort;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Tasks\Application\Wakeup\Actions\ScheduleWakeupAction;
use FlexCrm\Modules\Tasks\Application\Wakeup\WakeupWireCommandPort;

final readonly class WakeupWireCommandRepository implements WakeupWireCommandPort
{
    public function __construct(
        private ScopedDatabasePort $transactions,
        private OrgDirectoryRepositoryPort $directory,
        private ScheduleWakeupAction $schedule,
        private WireCommandStore $store = new WireCommandStore('tasks', 'tasks_wire_commands', false),
    ) {}

    public function apply(WireCall $call): WireResult
    {
        try {
            return $this->transactions->run(function () use ($call): WireResult {
                $db = $this->transactions->connection();
                $claim = $call->context;
                $scope = $this->transactions->scope();
                if ($scope->accountId !== $claim->accountId || $scope->incarnation !== $claim->incarnation
                    || $scope->scopeId !== $claim->companyId || $scope->scopeMode !== $claim->companyMode
                    || $scope->actorId !== $claim->actorId || $scope->activeRoleId !== $claim->activeRoleId
                    || $scope->activeRoleSlug !== $claim->activeRoleSlug
                    || $db->selectOne("SELECT current_user = 'crm_core_runtime' AND session_user = current_user AS ok", [], false)?->ok !== true) {
                    throw new WireError('tenant_scope_mismatch', 403, 'Wire claims do not match the admitted runtime scope.');
                }
                $this->store->tryLock($db, $call);
                $authority = $this->directory->wireAuthority($claim->accountId, $claim->actorId, $call->deadline->statementTimeoutMs());
                if (!$authority['active'] || $authority['policy_epoch'] !== $claim->policyEpoch || $authority['org_epoch'] !== $claim->orgEpoch) {
                    throw new WireError('authorization_changed', 409, 'Tenant authorization has changed.', true);
                }
                $replay = $this->store->observeReplay($db, $call);
                if ($replay !== null) {
                    return $replay;
                }
                $result = WireResult::applied($this->schedule->execute($db, $scope->scopeId, $call->payload()));
                $db->selectOne("SELECT pg_catalog.set_config('statement_timeout', ?, true)",
                    [(string) $call->deadline->statementTimeoutMs()], false);
                $this->store->remember($db, $call, $result);

                return $result;
            });
        } catch (WireReplayRace $race) {
            return $race->replay;
        }
    }
}
