<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Infrastructure\AzGuard;

use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\Authorization\FiltersAccessQueries;
use AzGuard\Contracts\Authorization\Restriction;
use AzGuard\Kernel\Decision\AccessPredicate;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Decision\RestrictionResult;
use AzGuard\Kernel\Decision\RoleContribution;

final readonly class TariffEntitlementRestriction implements Restriction, FiltersAccessQueries
{
    public function __construct(private FlexCrmAccessContext $context) {}

    public function key(): string { return 'tariff_entitlement'; }

    public function exemptsSuperAdmin(): bool { return false; }

    public function appliesTo(AccessRequest $request, EvaluationContext $context): bool
    {
        return $this->context->tariffApplies($request->permission()->local());
    }

    public function check(AccessRequest $request, EvaluationContext $context): RestrictionResult
    {
        return $this->context->featureEnabled($request->permission()->local())
            ? RestrictionResult::pass() : RestrictionResult::deny('tariff_feature_disabled');
    }

    public function predicate(AccessRequest $request, string $resourceType, EvaluationContext $context, Grant|RoleContribution|null $contribution = null): AccessPredicate
    {
        return !$this->appliesTo($request, $context) || $this->context->featureEnabled($request->permission()->local())
            ? AccessPredicate::pass() : AccessPredicate::deny();
    }
}
