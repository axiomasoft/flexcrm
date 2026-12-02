<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Support;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Kernel\Scope\{SchemaSearchPath, ScopeContext, ScopeMode, TenantBindingExpectation};
use FlexCrm\Sdk\Operations\OperationContext;
use ValueError;

/**
 * Builds a validated Notifications ScopeContext from an SDK OperationContext.
 */
final class NotificationsOperationScope
{
    /** @var list<string> */
    private const array SEARCH_PATH = ['comms', 'social', 'audit', 'integration', 'ext', 'pg_temp'];

    public static function fromContext(OperationContext $ctx, bool $system = false): ScopeContext
    {
        $incarnation = self::envOrDefault('FLEXCRM_NOTIFICATIONS_TENANT_INCARNATION', self::envOrDefault('AUDIT_TENANT_INCARNATION', 'v1'));
        $resourceRef = self::envOrDefault('FLEXCRM_NOTIFICATIONS_TENANT_RESOURCE_REF', self::envOrDefault('AUDIT_TENANT_RESOURCE_REF', 'account:'.$ctx->accountId->value));
        $generation = self::envOrDefault('FLEXCRM_NOTIFICATIONS_TENANT_RECOVERY_GENERATION', self::envOrDefault('AUDIT_TENANT_RECOVERY_GENERATION', '1'));

        try {
            $mode = $system ? ScopeMode::System : ScopeMode::from($ctx->companyMode);
            if (!$system && $ctx->activeCompanyId === null && $mode !== ScopeMode::HoldingAll) {
                throw new DomainProblem(ProblemCategory::Authorization, 'notifications.company_scope_required', 'Active company scope is required.');
            }

            return new ScopeContext(
                gucPrefix: 'flexcrm',
                accountId: $ctx->accountId->value,
                incarnation: $incarnation,
                scopeId: $system ? null : $ctx->activeCompanyId?->value,
                scopeMode: $mode,
                visibleScopeIds: $system ? [] : $ctx->visibleCompanyIds,
                actorId: $ctx->actorUserId->value,
                activeRoleId: $ctx->activeRoleId?->value,
                searchPath: SchemaSearchPath::from(self::SEARCH_PATH),
                scopeGucNoun: 'company',
                binding: new TenantBindingExpectation($resourceRef, $incarnation, $generation),
            );
        } catch (ValueError $e) {
            throw new DomainProblem(ProblemCategory::Authorization, 'notifications.scope_denied', $e->getMessage());
        }
    }

    private static function envOrDefault(string $name, string $fallback): string
    {
        $value = getenv($name);

        return is_string($value) && $value !== '' ? $value : $fallback;
    }
}
