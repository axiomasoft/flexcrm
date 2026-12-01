<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\Repositories;

use Closure;
use FlexChassis\Kernel\Scope\{SchemaSearchPath, ScopeContext};
use FlexChassis\Runtime\SafeTenantRuntime;
use FlexCrm\Modules\AgentRuntime\Contracts\RuntimePrincipal;
use FlexCrm\Modules\AgentRuntime\Infrastructure\Metering\TenantMeteringDatabase;
use Illuminate\Database\PostgresConnection;

final readonly class TenantAgentDatabase
{
    public function __construct(private TenantMeteringDatabase $tenant, private SafeTenantRuntime $runtime) {}

    /** @template T
     *  @param Closure(PostgresConnection): T $work
     *  @return T
     */
    public function run(RuntimePrincipal $principal, Closure $work): mixed
    {
        $scope = $principal->scope;
        $db = $this->tenant->connection();

        return $this->runtime->run($db, new ScopeContext(
            'flexcrm', $scope->accountId, $scope->incarnation, $principal->company(), $scope->scopeMode,
            [$principal->company()], $principal->actor(), $principal->role(),
            SchemaSearchPath::from(['ai', 'ai_agt', 'pg_temp']),
            activeRoleSlug: $scope->activeRoleSlug, scopeGucNoun: 'company', binding: $scope->binding,
            statementTimeoutMs: 2000,
        ), static fn () => $work($db));
    }
}
