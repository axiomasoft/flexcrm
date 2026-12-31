<?php

declare(strict_types=1);

namespace App\Operations;

use FlexCMS\Kernel\Database\ScopedDatabasePort;
use FlexCMS\Kernel\Entitlements\TariffGatePort;
use FlexCMS\Kernel\Identifiers\UuidV7 as Identifiers;
use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCMS\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Access\Application\Queries\DepartmentImpactQuery;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\AdmittedClaimsExtractor;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\FlexCrmAccessContext;
use FlexCrm\Modules\Projects\Application\Queries\DepartmentProjectImpactQuery;
use FlexCrm\Modules\Projects\Application\Queries\GetProjectInput;
use FlexCrm\Modules\Projects\Application\Queries\GetProjectQuery;
use FlexCMS\Sdk\Operations\OperationContext;
use FlexCMS\Sdk\ValueObjects\UuidV7;
use Illuminate\Database\Connection;

/** Internal projects.projects.get read for the admitted employee only. */
final readonly class AuthorizedProjectRead
{
    public function __construct(
        private ScopedDatabasePort $database,
        private AdmittedClaimsExtractor $claims,
        private AccessPipeline $pipeline,
        private TariffGatePort $tariff,
        private FieldPolicyEnforcer $fields,
        private DepartmentImpactQuery $access,
        private DepartmentProjectImpactQuery $projects,
        private GetProjectQuery $get,
    ) {}

    #[\NoDiscard]
    public function execute(string $projectId): array
    {
        if ($this->database->isActive() || !Identifiers::isValid($projectId)) {
            throw FlexCrmAccessContext::inactive();
        }
        $deadline = hrtime(true) + 2_000_000_000;
        $proof = $this->claims->extract(FlexCrmAccessContext::class.'.delegation')['proof'];
        $plan = $this->tariff->requireFeature($proof->accountId(), 'plan:base', false, $proof->policyEpoch());
        if (!$plan->allowed || $plan->stale || $plan->policyEpoch !== $proof->policyEpoch()) {
            throw FlexCrmAccessContext::inactive();
        }
        $this->access->prepare($proof);
        $resolve = function () use ($proof, $projectId): array {
            $state = $this->access->resolve($proof);
            $actor = $state['operator'];
            [$facts, $path] = $this->projects->readFacts($projectId, $actor->projectPaths());
            $acl = $this->access->acl('projects.project', [$projectId]);
            if (($state['features']->{'projects.core.enabled'} ?? false) !== true
                || !$actor->allows('projects.project.view', $facts, $acl[$projectId] ?? [])) {
                throw new DomainProblem(ProblemCategory::NotFound, 'projects.project_not_found', 'Project not found.');
            }

            return [$facts, $path, $state['version'], $actor->versions];
        };
        $before = $this->database->run($resolve);
        $grant = $this->pipeline->prepare('projects.project.view', ['projectId', 'title', 'version', 'effectiveProjectRole'],
            feature: 'projects.core.enabled', resource: $before[0]);

        return $this->pipeline->execute($grant, function (Connection $db) use ($grant, $projectId, $resolve, $before, $deadline): array {
            if ($grant->staleEntitlements || $grant->mutation || $grant->connection !== $db
                || $before !== $resolve() || hrtime(true) >= $deadline) {
                throw FlexCrmAccessContext::inactive();
            }
            $path = $before[1];
            // This transaction is owned by this read. Only the authenticated actor's verified path is installed.
            $db->scalar("SELECT pg_catalog.set_config('flexcrm.org_scope_ltree', ?, true)", [$path ?? ''], false);
            $ctx = new OperationContext(
                'crm',
                UuidV7::fromString($grant->accountId), UuidV7::fromString($grant->companyId), 'scoped', [$grant->companyId],
                UuidV7::fromString($grant->actorId), UuidV7::fromString($grant->activeRoleId), $path, ['plan:base'],
                $grant->policyEpoch, UuidV7::fromString(Identifiers::generate()), null,
                '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01', $deadline, 'in_process',
            );
            $project = $this->get->execute(new GetProjectInput($projectId), $ctx);

            return $this->fields->projectRead($grant->fields, (array) $project);
        });
    }
}
