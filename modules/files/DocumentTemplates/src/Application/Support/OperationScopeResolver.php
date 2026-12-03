<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Application\Support;

use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexCrm\Sdk\Operations\OperationContext;

final class OperationScopeResolver
{
    public static function resolve(?ScopeContext $boundScope, OperationContext $ctx): ScopeContext
    {
        if ($boundScope !== null) {
            return $boundScope;
        }

        return new ScopeContext(
            gucPrefix: 'flexcrm',
            accountId: (string) $ctx->accountId,
            incarnation: 'active',
            scopeId: (string) $ctx->activeCompanyId,
            scopeMode: ScopeMode::Scoped,
            visibleScopeIds: [(string) $ctx->activeCompanyId],
            actorId: (string) $ctx->actorUserId,
            activeRoleId: (string) ($ctx->activeRoleId ?? $ctx->actorUserId),
            searchPath: SchemaSearchPath::from(['files', 'ext']),
            scopeGucNoun: 'company',
        );
    }
}
