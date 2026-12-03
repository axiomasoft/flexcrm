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
use Closure;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionCatalog;
use Throwable;

/**
 * Unbypassable per-user `AppSeat` entitlement restriction (`ADR-N20`, `S05 §2.1`, `S11`).
 *
 * CRITICAL INVARIANT: `exemptsSuperAdmin()` strictly returns `false` — account owners
 * and superadmins can NEVER bypass `UserAppSeat` allocation checks.
 */
final readonly class AppSeatEntitlementRestriction implements Restriction, FiltersAccessQueries
{
    /**
     * @param ?Closure(string $accountId, string $subjectId, string $slotKey): bool $seatChecker Fail-closed lookup for active user AppSeat
     */
    public function __construct(
        private ?CompiledPermissionCatalog $catalog = null,
        private ?Closure $seatChecker = null,
    ) {}

    public function key(): string
    {
        return 'app_seat_entitlement';
    }

    public function exemptsSuperAdmin(): bool
    {
        return false;
    }

    public function appliesTo(AccessRequest $request, EvaluationContext $context): bool
    {
        $entry = $this->catalog?->find($request->permission()->local());

        return $entry !== null && $entry->requiresAppSeat && str_starts_with($entry->tariffSlot, 'app:');
    }

    public function check(AccessRequest $request, EvaluationContext $context): RestrictionResult
    {
        if (!$this->appliesTo($request, $context)) {
            return RestrictionResult::pass();
        }

        return $this->hasActiveAppSeat($request, $context)
            ? RestrictionResult::pass()
            : RestrictionResult::deny('app_seat_required');
    }

    public function predicate(
        AccessRequest $request,
        string $resourceType,
        EvaluationContext $context,
        Grant|RoleContribution|null $contribution = null,
    ): AccessPredicate {
        if (!$this->appliesTo($request, $context)) {
            return AccessPredicate::pass();
        }

        return $this->hasActiveAppSeat($request, $context)
            ? AccessPredicate::pass()
            : AccessPredicate::deny();
    }

    private function hasActiveAppSeat(AccessRequest $request, EvaluationContext $context): bool
    {
        $entry = $this->catalog?->find($request->permission()->local());
        if ($entry === null || !$entry->requiresAppSeat) {
            return true;
        }

        $accountId = $context->scope()->tenant->id();
        $subjectId = $request->subject()->id();
        if ($accountId === null || $accountId === '' || $subjectId === '' || $this->seatChecker === null) {
            return false;
        }

        try {
            return ($this->seatChecker)($accountId, $subjectId, $entry->tariffSlot) === true;
        } catch (Throwable) {
            return false;
        }
    }
}
