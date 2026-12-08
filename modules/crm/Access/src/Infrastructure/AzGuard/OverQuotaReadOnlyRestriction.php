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
use FlexCrm\Modules\Access\Application\Services\SignedTariffGate;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionCatalog;
use Throwable;

/**
 * Enforces read-only mode on write/mutation permissions when an individual seat assignment
 * is `read_only_excess` or the slot/account is `suspended_unpaid` (`ADR-N20`, `ADR-N23`, `ADR-N39`, `S11`).
 *
 * Paid `active` seats continue full read/write even while their pool is in `over_quota_enforced`.
 * CRITICAL INVARIANT: `exemptsSuperAdmin()` strictly returns `false`.
 */
final readonly class OverQuotaReadOnlyRestriction implements Restriction, FiltersAccessQueries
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
     * Seat/slot states that strictly block mutations (ADR-N39: `over_quota_enforced` itself
     * does NOT block paid `active` seats; only `read_only_excess` seats and `suspended_unpaid` block writes).
     *
     * @var list<string>
     */
    private const array BLOCKING_STATES = [
        'read_only_excess',
        'suspended_unpaid',
    ];

    /**
     * @param ?Closure(string $accountId, string $subjectId, string $permission): string $poolStateResolver Returns effective seat/slot state
     */
    public function __construct(
        private ?Closure $poolStateResolver = null,
        private ?SignedTariffGate $signedTariffGate = null,
        private ?CompiledPermissionCatalog $catalog = null,
    ) {}

    public function key(): string
    {
        return 'over_quota_read_only';
    }

    public function exemptsSuperAdmin(): bool
    {
        return false;
    }

    public function appliesTo(AccessRequest $request, EvaluationContext $context): bool
    {
        return !$this->isReadOnlyPermission($request->permission()->local());
    }

    public function check(AccessRequest $request, EvaluationContext $context): RestrictionResult
    {
        if (!$this->appliesTo($request, $context)) {
            return RestrictionResult::pass();
        }

        return $this->isBlockedByQuota($request, $context)
            ? RestrictionResult::deny('over_quota_read_only')
            : RestrictionResult::pass();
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

        return $this->isBlockedByQuota($request, $context)
            ? AccessPredicate::deny()
            : AccessPredicate::pass();
    }

    private function isBlockedByQuota(AccessRequest $request, EvaluationContext $context): bool
    {
        if ($this->poolStateResolver === null && $this->signedTariffGate === null) {
            return false;
        }

        $accountId = $context->scope()->tenant->id();
        if ($accountId === null || $accountId === '') {
            return true;
        }

        $permission = $request->permission()->local();
        $subjectId = $request->subject()->id();

        try {
            if ($this->poolStateResolver !== null) {
                $state = ($this->poolStateResolver)($accountId, $subjectId, $permission);
            } elseif ($this->signedTariffGate !== null) {
                $slot = $this->catalog?->entryForKeyOrAlias($permission)?->tariffSlot ?? SignedTariffGate::BASE_SLOT_KEY;
                $state = $this->signedTariffGate->resolveEffectiveSeatWriteState($accountId, $subjectId, $slot);
            } else {
                return false;
            }

            return in_array($state, self::BLOCKING_STATES, true);
        } catch (Throwable) {
            return true;
        }
    }

    private function isReadOnlyPermission(string $permissionKey): bool
    {
        $parts = explode('.', $permissionKey);
        $action = end($parts);

        return is_string($action) && in_array($action, self::READ_ONLY_ACTIONS, true);
    }
}
