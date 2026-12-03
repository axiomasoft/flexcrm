<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Runtime\Services;

use Closure;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Workflows\Domain\Runtime\WorkflowActor;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use Illuminate\Database\ConnectionInterface;
use LogicException;

final readonly class WorkflowAccess
{
    public function __construct(private AccessPipeline $access, private TariffGatePort $tariff) {}

    public function prepare(string $permission, ?array $input = null, bool $approvals = false, array $readFields = []): PreparedAuthorization
    {
        $feature = $approvals ? 'tasks.approvals' : 'tasks.dynamic_workflows';
        $fields = $input === null ? $readFields : WorkflowFieldPaths::input($input);
        $auth = $this->access->prepare($permission, $fields, $feature, $input);
        if ($auth->connection->transactionLevel() !== 0 || !$auth->mutation && $input !== null) {
            throw new LogicException('Workflow authorization requires transaction level zero.');
        }
        $this->tariff->requireFeature($auth->accountId, $feature, $input !== null, $auth->policyEpoch);
        if ($approvals) {
            $this->tariff->requireFeature($auth->accountId, 'tasks.dynamic_workflows', $input !== null, $auth->policyEpoch);
        }

        return $auth;
    }

    public function requireApprovals(PreparedAuthorization $auth): void
    {
        $this->tariff->requireFeature($auth->accountId, 'tasks.approvals', $auth->mutation, $auth->policyEpoch);
    }

    public function run(PreparedAuthorization $auth, Closure $work): mixed
    {
        $actor = new WorkflowActor($auth->accountId, $auth->companyId, $auth->actorId, $auth->activeRoleId,
            'human');

        return $this->access->execute($auth,
            static fn (ConnectionInterface $db): mixed => $work($db, $actor));
    }

    public function requireApprovalScope(PreparedAuthorization $auth): void
    {
        if ($auth->dataScope === 'own' && $auth->condition === [] && $auth->stageScope === []
            && in_array($auth->companyId, $auth->companyScopeIds, true)) {
            return;
        }

        $this->requireCompanyScope($auth);
    }

    public function requireCompanyScope(PreparedAuthorization $auth): void
    {
        if (!in_array($auth->dataScope, ['company', 'holding_all', 'holding_subtree'], true) || $auth->condition !== [] || $auth->stageScope !== []
            || !in_array($auth->companyId, $auth->companyScopeIds, true)) {
            throw WorkflowsProblems::fromCode('authorization_denied', 403);
        }
    }
}
