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
use Throwable;

/**
 * Enforces read-only mode on write/mutation permissions when an account or seat pool is
 * in over-quota or suspended state (`ADR-N20`, `S05 §2.1`, `S11`).
 *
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

    /** @var list<string> */
    private const array BLOCKING_STATES = [
        'read_only_over_quota',
        'over_quota_enforced',
        'frozen_over_quota',
        'blocked_over_quota',
        'suspended_unpaid',
    ];

    /**
     * @param ?Closure(string $accountId, string $subjectId, string $permission): string $poolStateResolver Returns pool/seat state
     */
    public function __construct(
        private ?Closure $poolStateResolver = null,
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
        if ($this->poolStateResolver === null) {
            return false;
        }

        $accountId = $context->scope()->tenant->id();
        if ($accountId === null || $accountId === '') {
            return true;
        }

        try {
            $state = ($this->poolStateResolver)($accountId, $request->subject()->id(), $request->permission()->local());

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
