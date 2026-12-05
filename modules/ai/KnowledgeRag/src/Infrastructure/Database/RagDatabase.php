<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Infrastructure\Database;

use Closure;
use FlexChassis\Kernel\Scope\{SchemaSearchPath, ScopeContext, ScopeMode, TenantBindingExpectation};
use FlexChassis\Runtime\SafeTenantRuntime;
use FlexCrm\Modules\McpHub\Contracts\McpCallContext;
use Illuminate\Database\{DatabaseManager, PostgresConnection};
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Uid\Ulid;

final readonly class RagDatabase
{
    public function __construct(private DatabaseManager $connections, private SafeTenantRuntime $runtime) {}

    public static function tenantId(string $company): string
    {
        if (!Str::isUuid($company)) {
            throw new RuntimeException('RAG requires a company UUID.');
        }

        return Ulid::fromBinary(hex2bin(str_replace('-', '', $company)))->toBase32();
    }

    public function run(McpCallContext $context, Closure $work): mixed
    {
        $identity = $context->principal->identity;
        $deadline = $context->deadline->remainingMs();
        $prefix = 'proxyma.policy.project_defaults.';
        if ($deadline < 1 || $identity->accountId !== config($prefix.'tenant_account_id')
            || $identity->incarnation !== config($prefix.'tenant_incarnation')
            || ScopeMode::from($identity->companyMode)->isSystem()) {
            throw new RuntimeException('RAG requires a current company binding.');
        }
        $db = $this->connections->connection('pgsql');
        if (!$db instanceof PostgresConnection || !in_array($db->getConfig('username'), ['ai_gateway_runtime', 'ai_gateway_worker'], true)) {
            throw new RuntimeException('RAG requires a tenant AI role.');
        }
        $scope = new ScopeContext(
            'flexcrm', $identity->accountId, $identity->incarnation, $identity->companyId,
            ScopeMode::Scoped, [$identity->companyId], $identity->actorId, $identity->activeRoleId,
            SchemaSearchPath::from(['ai', 'ai_knk', 'ai_agt', 'ext', 'pg_temp']),
            ['flexcrm.knowkit_tenant_ulid' => self::tenantId($identity->companyId)],
            activeRoleSlug: $identity->activeRoleSlug, scopeGucNoun: 'company',
            binding: new TenantBindingExpectation(
                (string) config($prefix.'tenant_resource_ref'), $identity->incarnation,
                (string) config($prefix.'tenant_recovery_generation'),
            ), statementTimeoutMs: min(2000, $deadline),
        );

        return $this->runtime->run($db, $scope, static function ($db) use ($work): mixed {
            // A fresh primary read fences local tombstones without standby replay lag.
            if ($db->scalar("SELECT NOT pg_is_in_recovery() AND current_setting('server_version_num')::int / 10000 = 19", [], false) !== true) {
                throw new RuntimeException('RAG requires the PostgreSQL 19 primary.');
            }

            return $work($db);
        });
    }
}
