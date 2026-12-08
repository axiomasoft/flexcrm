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
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Access\Application\Services\SignedTariffGate;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionCatalog;
use Throwable;

/**
 * Unbypassable per-user `AppSeat` entitlement restriction (`ADR-N20`, `ADR-N39`, `S05 §2.1`, `S11`).
 *
 * CRITICAL INVARIANT: `exemptsSuperAdmin()` strictly returns `false` — account owners
 * and superadmins can NEVER bypass `UserAppSeat` allocation checks.
 */
final readonly class AppSeatEntitlementRestriction implements Restriction, FiltersAccessQueries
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

    /**
     * @param ?Closure(string $accountId, string $subjectId, string $slotKey): bool $seatChecker Fail-closed lookup for active user AppSeat
     */
    public function __construct(
        private ?CompiledPermissionCatalog $catalog = null,
        private ?Closure $seatChecker = null,
        private ?SignedTariffGate $signedTariffGate = null,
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
        $entry = $this->catalog?->entryForKeyOrAlias($request->permission()->local());

        return $entry !== null && $entry->requiresAppSeat && $entry->tariffSlot !== null && str_starts_with($entry->tariffSlot, 'app:');
    }

    public function check(AccessRequest $request, EvaluationContext $context): RestrictionResult
    {
        if (!$this->appliesTo($request, $context)) {
            return RestrictionResult::pass();
        }

        $denialReason = $this->evaluateDenialReason($request, $context);

        return $denialReason === null
            ? RestrictionResult::pass()
            : RestrictionResult::deny($denialReason);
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

        return $this->evaluateDenialReason($request, $context) === null
            ? AccessPredicate::pass()
            : AccessPredicate::deny();
    }

    private function evaluateDenialReason(AccessRequest $request, EvaluationContext $context): ?string
    {
        $permission = $request->permission()->local();
        $entry = $this->catalog?->entryForKeyOrAlias($permission);
        if ($entry === null || !$entry->requiresAppSeat) {
            return null;
        }

        $accountId = $context->scope()->tenant->id();
        $subjectId = $request->subject()->id();
        if ($accountId === null || $accountId === '' || $subjectId === '') {
            return 'app_seat_required';
        }

        if ($this->seatChecker !== null) {
            try {
                return ($this->seatChecker)($accountId, $subjectId, $entry->tariffSlot) === true
                    ? null
                    : 'app_seat_required';
            } catch (Throwable) {
                return 'app_seat_required';
            }
        }

        if ($this->signedTariffGate === null) {
            return 'app_seat_required';
        }

        $intent = $this->isReadOnlyPermission($permission)
            ? SignedTariffGate::INTENT_READ
            : SignedTariffGate::INTENT_MUTATE;

        try {
            $decision = $this->signedTariffGate->requireAppSeat($accountId, $subjectId, $entry->tariffSlot, $intent);

            return $decision['allowed'] ? null : 'app_seat_required';
        } catch (DomainProblem $problem) {
            return match ($problem->errorCode) {
                'entitlements.over_quota_read_only' => 'over_quota_read_only',
                'entitlements.invalid_custody_proof' => 'invalid_custody_proof',
                default => 'app_seat_required',
            };
        } catch (Throwable) {
            return 'app_seat_required';
        }
    }

    private function isReadOnlyPermission(string $permissionKey): bool
    {
        $parts = explode('.', $permissionKey);
        $action = end($parts);

        return is_string($action) && in_array($action, self::READ_ONLY_ACTIONS, true);
    }
}
