<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Application\Approval\Services;

use Closure;
use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;
use FlexCrm\Modules\DynamicProcesses\Application\Approval\AbsenceLookup;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\Services\WorkflowAccess;
use FlexCrm\Modules\DynamicProcesses\Domain\Approval\ApprovalSpec;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowProblem;
use Illuminate\Database\ConnectionInterface;

final readonly class PrepareApprovers
{
    public function __construct(private ApproverResolver $resolver, private AbsenceLookup $absence, private WorkflowAccess $access) {}

    public function forGraph(PreparedAuthorization $auth, array $graph, string $initiator, ?string $dept): array
    {
        $nodes = array_filter($graph['nodes'], static fn (array $node): bool => $node['type'] === 'approval');
        if ($nodes === []) {
            return [];
        }
        $this->access->requireApprovals($auth);
        if (!$this->absence->available()) {
            return $this->access->run($auth, fn (ConnectionInterface $db): array => $this->plans($nodes,
                fn (ApprovalSpec $spec): array => $this->resolver->local($db, $auth->companyId, $initiator, $dept, $spec)));
        }

        return $this->plans($nodes, fn (ApprovalSpec $spec): array => $this->resolver->prepare(
            fn (Closure $read): mixed => $this->access->run($auth, $read), $auth->companyId, $initiator, $dept, $spec));
    }

    private function plans(array $nodes, Closure $resolve): array
    {
        $plans = [];
        foreach ($nodes as $node) {
            $spec = ApprovalSpec::parse($node, static fn (string $role): bool => true);
            try {
                $plans[$node['id']] = $resolve($spec);
            } catch (WorkflowProblem $error) {
                $plans[$node['id']] = $error->errorCode;
            }
        }

        return $plans;
    }
}
