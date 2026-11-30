<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Infrastructure\AzGuard;

use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\Authorization\FiltersAccessQueries;
use AzGuard\Contracts\Authorization\GrantCondition;
use AzGuard\Kernel\Decision\AccessPredicate;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Decision\RoleContribution;

final readonly class ActiveRoleGrantCondition implements GrantCondition, FiltersAccessQueries
{
    public function __construct(private FlexCrmAccessContext $context, private PreResolvedOrgScopeCompiler $scope) {}

    public function allows(Grant|RoleContribution $grant, AccessRequest $request, EvaluationContext $context): bool
    {
        return $this->matches($grant, $request, $context)
            && $this->scope->allows($this->context->snapshot()['permissions'][$request->permission()->local()],
                $request->permission()->local(), $request->resource());
    }

    public function predicate(AccessRequest $request, string $resourceType, EvaluationContext $context, Grant|RoleContribution|null $contribution = null): AccessPredicate
    {
        return $contribution !== null && $this->matches($contribution, $request, $context)
            ? $this->scope->predicate($request, $resourceType, $context, $contribution)
            : AccessPredicate::deny();
    }

    private function matches(Grant|RoleContribution $grant, AccessRequest $request, EvaluationContext $context): bool
    {
        $permission = $request->permission()->local();
        $expected = $this->context->snapshot()['permissions'][$permission] ?? null;

        return $this->context->verifiedPermission($permission) && $this->context->matches($context, $request->subject())
            && ($grant->fields()['role_id'] ?? null) === $this->context->claims()['active_role_id']
            && $expected !== null && $expected['effect'] === 'allow';
    }
}
