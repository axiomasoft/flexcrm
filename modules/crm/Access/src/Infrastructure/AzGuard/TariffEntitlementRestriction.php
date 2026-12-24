<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\AzGuard;

use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\Authorization\FiltersAccessQueries;
use AzGuard\Contracts\Authorization\Restriction;
use AzGuard\Kernel\Decision\AccessPredicate;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Decision\RestrictionResult;
use AzGuard\Kernel\Decision\RoleContribution;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionCatalog;
use Throwable;

/**
 * Unbypassable tariff entitlement restriction (`ADR-N20`, `ADR-N39`, `S05 §2.1`, `S11`).
 *
 * CRITICAL INVARIANT: `exemptsSuperAdmin()` strictly returns `false` — account owners
 * and superadmins can NEVER bypass account tariff restrictions.
 */
final readonly class TariffEntitlementRestriction implements Restriction, FiltersAccessQueries
{
    /** @var list<string> */
    private const array READ_ONLY_ACTIONS = [
        'view',
        'read',
        'list',
        'search',
        'inspect',
        'explain',
        'export',
        'calculate',
    ];

    public function __construct(
        private ?FlexCrmAccessContext $context = null,
        private ?TariffGatePort $tariffGate = null,
        private ?CompiledPermissionCatalog $catalog = null,
    ) {}

    public function key(): string
    {
        return 'tariff_entitlement';
    }

    public function exemptsSuperAdmin(): bool
    {
        return false;
    }

    public function appliesTo(AccessRequest $request, EvaluationContext $context): bool
    {
        $permission = $request->permission()->local();
        if ($this->context?->tariffApplies($permission)) {
            return true;
        }

        if ($this->catalog !== null) {
            return $this->catalog->entryForKeyOrAlias($permission) !== null;
        }

        return true;
    }

    public function check(AccessRequest $request, EvaluationContext $context): RestrictionResult
    {
        return $this->isEntitled($request, $context)
            ? RestrictionResult::pass()
            : RestrictionResult::deny('tariff_feature_disabled');
    }

    public function predicate(
        AccessRequest $request,
        string $resourceType,
        EvaluationContext $context,
        Grant|RoleContribution|null $contribution = null,
    ): AccessPredicate {
        return !$this->appliesTo($request, $context) || $this->isEntitled($request, $context)
            ? AccessPredicate::pass()
            : AccessPredicate::deny();
    }

    private function isEntitled(AccessRequest $request, EvaluationContext $context): bool
    {
        $permission = $request->permission()->local();

        if ($this->context?->tariffApplies($permission) && !$this->context->featureEnabled($permission)) {
            return false;
        }
        if ($this->context !== null && $this->tariffGate === null) {
            return $this->context->featureEnabled($permission);
        }

        $slot = $this->catalog?->entryForKeyOrAlias($permission)?->tariffSlot ?? 'plan:base';
        if ($this->tariffGate === null) {
            // Without an external TariffGate wired, only plan:base is permitted in E6.2 baseline; paid slots fail closed.
            return $slot === 'plan:base';
        }

        $accountId = $context->scope()->tenant->id();
        if ($accountId === null || $accountId === '') {
            return false;
        }

        try {
            $isWrite = !$this->isReadOnlyPermission($permission);

            return $this->tariffGate->hasFeature($accountId, $slot, write: $isWrite);
        } catch (Throwable) {
            return false;
        }
    }

    private function isReadOnlyPermission(string $permissionKey): bool
    {
        $parts = explode('.', $permissionKey);
        $action = end($parts);

        return is_string($action) && in_array($action, self::READ_ONLY_ACTIONS, true);
    }
}
