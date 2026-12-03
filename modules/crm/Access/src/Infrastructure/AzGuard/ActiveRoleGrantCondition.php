<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\AzGuard;

use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\Authorization\FiltersAccessQueries;
use AzGuard\Contracts\Authorization\GrantCondition;
use AzGuard\Kernel\Decision\AccessPredicate;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Decision\RoleContribution;
use Closure;

/**
 * Enforces the SingleActiveRole invariant (`|active_roles| = 1`): returns `true` strictly when
 * the grant contribution belongs to the actor's current `active_role_id` (or is a valid non-expired
 * `access.acc_entity_shares` grant bound to the current actor/session) (`ADR-N18`, `S05 §2.1`).
 */
final readonly class ActiveRoleGrantCondition implements GrantCondition, FiltersAccessQueries
{
    /**
     * @param ?Closure(AccessRequest, EvaluationContext): ?string $activeRoleResolver Optional standalone resolver for unit/repository evaluation
     */
    public function __construct(
        private ?FlexCrmAccessContext $context = null,
        private ?PreResolvedOrgScopeCompiler $scope = null,
        private ?Closure $activeRoleResolver = null,
    ) {}

    public function allows(Grant|RoleContribution $grant, AccessRequest $request, EvaluationContext $context): bool
    {
        if ($this->context !== null && $this->scope !== null && $this->activeRoleResolver === null) {
            if ($this->isValidEntityShare($grant, $context)) {
                return $this->context->matches($context, $request->subject());
            }

            return $this->matchesHostContext($grant, $request, $context)
                && $this->scope->allows(
                    $this->context->snapshot()['permissions'][$request->permission()->local()],
                    $request->permission()->local(),
                    $request->resource(),
                );
        }

        if ($this->isValidEntityShare($grant, $context)) {
            return true;
        }

        $activeRoleId = $this->resolveActiveRoleId($request, $context);
        $grantRoleId = $grant->fields()['role_id'] ?? null;

        return is_string($activeRoleId)
            && $activeRoleId !== ''
            && is_string($grantRoleId)
            && hash_equals($activeRoleId, $grantRoleId);
    }

    public function predicate(
        AccessRequest $request,
        string $resourceType,
        EvaluationContext $context,
        Grant|RoleContribution|null $contribution = null,
    ): AccessPredicate {
        if ($contribution === null) {
            return AccessPredicate::deny();
        }

        if ($this->context !== null && $this->scope !== null && $this->activeRoleResolver === null) {
            if ($this->isValidEntityShare($contribution, $context)) {
                return $this->entitySharePredicate($contribution);
            }

            return $this->matchesHostContext($contribution, $request, $context)
                ? $this->scope->predicate($request, $resourceType, $context, $contribution)
                : AccessPredicate::deny();
        }

        if ($this->isValidEntityShare($contribution, $context)) {
            return $this->entitySharePredicate($contribution);
        }

        $activeRoleId = $this->resolveActiveRoleId($request, $context);
        $grantRoleId = $contribution->fields()['role_id'] ?? null;

        return is_string($activeRoleId)
            && $activeRoleId !== ''
            && is_string($grantRoleId)
            && hash_equals($activeRoleId, $grantRoleId)
            ? AccessPredicate::pass()
            : AccessPredicate::deny();
    }

    private function entitySharePredicate(Grant|RoleContribution $contribution): AccessPredicate
    {
        $fields = $contribution->fields();
        $companyId = $fields['company_id'] ?? null;
        $resourceRef = $fields['resource_ref'] ?? null;

        if (!is_string($companyId) || $companyId === '' || !is_string($resourceRef) || $resourceRef === '') {
            return AccessPredicate::deny();
        }

        $parts = explode(':', $resourceRef, 2);
        $resourceId = count($parts) === 2 ? $parts[1] : $resourceRef;
        if ($resourceId === '') {
            return AccessPredicate::deny();
        }

        return AccessPredicate::all(
            AccessPredicate::notNull('company_id'),
            AccessPredicate::eq('company_id', $companyId),
            AccessPredicate::notNull('id'),
            AccessPredicate::eq('id', $resourceId),
        );
    }

    private function matchesHostContext(Grant|RoleContribution $grant, AccessRequest $request, EvaluationContext $context): bool
    {
        if ($this->context === null) {
            return false;
        }

        $permission = $request->permission()->local();
        $expected = $this->context->snapshot()['permissions'][$permission] ?? null;

        return $this->context->verifiedPermission($permission)
            && $this->context->matches($context, $request->subject())
            && ($grant->fields()['role_id'] ?? null) === $this->context->claims()['active_role_id']
            && $expected !== null
            && $expected['effect'] === 'allow';
    }

    private function isValidEntityShare(Grant|RoleContribution $grant, EvaluationContext $context): bool
    {
        if (($grant->fields()['grant_origin'] ?? null) !== 'entity_share') {
            return false;
        }

        if (!$grant->activeAt($context->now())) {
            return false;
        }

        $shareId = $grant->fields()['share_id'] ?? null;

        return is_string($shareId) && $shareId !== '';
    }

    private function resolveActiveRoleId(AccessRequest $request, EvaluationContext $context): ?string
    {
        if ($this->activeRoleResolver !== null) {
            return ($this->activeRoleResolver)($request, $context);
        }

        if ($this->context !== null) {
            $claims = $this->context->claims();

            return is_string($claims['active_role_id'] ?? null) ? $claims['active_role_id'] : null;
        }

        return null;
    }
}
