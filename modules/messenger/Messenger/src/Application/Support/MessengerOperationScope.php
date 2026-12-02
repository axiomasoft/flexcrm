<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Support;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Kernel\Scope\{SchemaSearchPath, ScopeContext, ScopeMode, TenantBindingExpectation};
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Sdk\Operations\OperationContext;
use InvalidArgumentException;
use ValueError;

/**
 * Builds validated Messenger ScopeContext / MessengerAccess from an SDK OperationContext.
 */
final class MessengerOperationScope
{
    /** @var list<string> */
    private const array SEARCH_PATH = ['messenger', 'comms', 'notifications', 'audit', 'integration', 'ext', 'pg_temp'];

    /** @param list<string> $capabilities */
    public static function access(OperationContext $ctx, array $capabilities = []): MessengerAccess
    {
        if ($ctx->activeCompanyId === null) {
            throw new DomainProblem(ProblemCategory::Authorization, 'messenger.company_scope_required', 'Active company scope is required.');
        }
        if ($ctx->activeRoleId === null) {
            throw new DomainProblem(ProblemCategory::Authorization, 'messenger.active_role_required', 'Active role is required.');
        }

        $incarnation = self::envOrDefault('MESSENGER_TENANT_INCARNATION', self::envOrDefault('AUDIT_TENANT_INCARNATION', 'v1'));
        $resourceRef = self::envOrDefault('MESSENGER_TENANT_RESOURCE_REF', self::envOrDefault('AUDIT_TENANT_RESOURCE_REF', 'account:'.$ctx->accountId->value));
        $generation = self::envOrDefault('MESSENGER_TENANT_RECOVERY_GENERATION', self::envOrDefault('AUDIT_TENANT_RECOVERY_GENERATION', '1'));

        try {
            $mode = ScopeMode::from($ctx->companyMode);
            if ($mode->isSystem()) {
                throw new DomainProblem(ProblemCategory::Authorization, 'messenger.access_denied', 'System scope is not allowed for user messenger operations.');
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

            return new MessengerAccess($scope, false, $capabilities);
        } catch (ValueError|InvalidArgumentException $e) {
            throw new DomainProblem(ProblemCategory::Authorization, 'messenger.access_denied', $e->getMessage());
        }
    }

    public static function system(OperationContext $ctx): ScopeContext
    {
        $incarnation = self::envOrDefault('MESSENGER_TENANT_INCARNATION', self::envOrDefault('AUDIT_TENANT_INCARNATION', 'v1'));
        $resourceRef = self::envOrDefault('MESSENGER_TENANT_RESOURCE_REF', self::envOrDefault('AUDIT_TENANT_RESOURCE_REF', 'account:'.$ctx->accountId->value));
        $generation = self::envOrDefault('MESSENGER_TENANT_RECOVERY_GENERATION', self::envOrDefault('AUDIT_TENANT_RECOVERY_GENERATION', '1'));

        return new ScopeContext(
            gucPrefix: 'flexcrm',
            accountId: $ctx->accountId->value,
            incarnation: $incarnation,
            scopeId: $ctx->activeCompanyId?->value,
            scopeMode: ScopeMode::System,
            visibleScopeIds: [],
            actorId: $ctx->actorUserId->value,
            activeRoleId: null,
            searchPath: SchemaSearchPath::from(self::SEARCH_PATH),
            scopeGucNoun: 'company',
            binding: new TenantBindingExpectation($resourceRef, $incarnation, $generation),
        );
    }

    private static function envOrDefault(string $name, string $fallback): string
    {
        $value = getenv($name);

        return is_string($value) && $value !== '' ? $value : $fallback;
    }
}
