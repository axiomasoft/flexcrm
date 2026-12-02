<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Support;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Kernel\Scope\{SchemaSearchPath, ScopeContext, ScopeMode, TenantBindingExpectation};
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use FlexCrm\Sdk\Operations\OperationContext;
use InvalidArgumentException;
use ValueError;

/**
 * Builds a validated FeedAccess from an SDK OperationContext.
 */
final class FeedOperationScope
{
    /** @var list<string> */
    private const array SEARCH_PATH = ['feed', 'social', 'audit', 'integration', 'ext', 'pg_temp'];

    /** @param list<string> $capabilities */
    public static function access(OperationContext $ctx, array $capabilities = []): FeedAccess
    {
        if ($ctx->activeCompanyId === null) {
            throw new DomainProblem(ProblemCategory::Authorization, 'feed.company_scope_required', 'Active company scope is required.');
        }
        if ($ctx->activeRoleId === null) {
            throw new DomainProblem(ProblemCategory::Authorization, 'feed.active_role_required', 'Active role is required.');
        }

        $incarnation = self::envOrDefault('FEED_TENANT_INCARNATION', self::envOrDefault('AUDIT_TENANT_INCARNATION', 'v1'));
        $resourceRef = self::envOrDefault('FEED_TENANT_RESOURCE_REF', self::envOrDefault('AUDIT_TENANT_RESOURCE_REF', 'account:'.$ctx->accountId->value));
        $generation = self::envOrDefault('FEED_TENANT_RECOVERY_GENERATION', self::envOrDefault('AUDIT_TENANT_RECOVERY_GENERATION', '1'));

        try {
            $mode = ScopeMode::from($ctx->companyMode);
            if ($mode->isSystem()) {
                throw new DomainProblem(ProblemCategory::Authorization, 'feed.access_denied', 'System scope is not allowed for user feed operations.');
            }

            $scope = new ScopeContext(
                gucPrefix: 'flexcrm',
                accountId: $ctx->accountId->value,
                incarnation: $incarnation,
                scopeId: $ctx->activeCompanyId->value,
                scopeMode: $mode,
                visibleScopeIds: $ctx->visibleCompanyIds,
                actorId: $ctx->actorUserId->value,
                activeRoleId: $ctx->activeRoleId->value,
                searchPath: SchemaSearchPath::from(self::SEARCH_PATH),
                scopeGucNoun: 'company',
                binding: new TenantBindingExpectation($resourceRef, $incarnation, $generation),
            );

            return new FeedAccess($scope, $capabilities);
        } catch (ValueError|InvalidArgumentException $e) {
            throw new DomainProblem(ProblemCategory::Authorization, 'feed.access_denied', $e->getMessage());
        }
    }

    private static function envOrDefault(string $name, string $fallback): string
    {
        $value = getenv($name);

        return is_string($value) && $value !== '' ? $value : $fallback;
    }
}
