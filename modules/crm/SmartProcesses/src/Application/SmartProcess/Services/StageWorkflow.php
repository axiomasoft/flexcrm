<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\SmartProcess\Services;

use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\SmartProcesses\Domain\Problems\SmartProcessesProblems;
use FlexCrm\Modules\Workflows\Contracts\StageWorkflowFailure;
use FlexCrm\Modules\Workflows\Contracts\StageWorkflowStarter;
use Illuminate\Database\ConnectionInterface;
use stdClass;

final readonly class StageWorkflow
{
    public function __construct(
        private SmartProcessAccess $access,
        private TariffGatePort $tariff,
        private StageWorkflowStarter $starter,
    ) {}

    public function prepare(PreparedAuthorization $auth, string $definition): array
    {
        $this->tariff->requireFeature($auth->accountId, 'tasks.dynamic_workflows', true, $auth->policyEpoch);

        try {
            [$version, $department] = $this->access->run(
                $auth,
                fn (ConnectionInterface $db): array => $this->starter->loadPublishedAndDepartment($db, $auth, $definition),
            );

            return $this->starter->prepareApprovers($auth, $version, $department);
        } catch (StageWorkflowFailure $error) {
            throw SmartProcessesProblems::fromCode($error->errorCode, $error->httpStatus());
        }
    }

    public function start(ConnectionInterface $db, PreparedAuthorization $auth, string $definition, array $prepared, stdClass $record): ?string
    {
        try {
            return $this->starter->start($db, $auth, $definition, $prepared, $record);
        } catch (StageWorkflowFailure $error) {
            throw SmartProcessesProblems::fromCode($error->errorCode, $error->httpStatus());
        }
    }
}
