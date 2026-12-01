<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\Metering;

use Closure;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Runtime\SafeTenantRuntime;
use FlexChassis\Wire\Signing\WireContext;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\PostgresConnection;
use RuntimeException;

final readonly class TenantMeteringDatabase
{
    public function __construct(private DatabaseManager $connections, private SafeTenantRuntime $runtime) {}

    public function connection(): PostgresConnection
    {
        $db = $this->connections->connection('pgsql');
        if (!$db instanceof PostgresConnection || !self::isTenantDatabase($db->getDatabaseName())
            || !in_array($db->getConfig('username'), ['ai_gateway_runtime', 'ai_gateway_worker'], true)
            || $db->scalar("SELECT current_setting('server_version_num')::int / 10000 = 19", [], false) !== true) {
            throw new RuntimeException('AI metering requires a scoped PostgreSQL 19 AI tenant connection.');
        }
        return $db;
    }

    private static function isTenantDatabase(string $database): bool
    {
        return preg_match('/\Aacc_[0-9a-f]+\z/', $database) === 1
            || (preg_match('/\Aacc_[0-9a-f]{16}_sim_([0-9a-f]{8})\z/', $database, $match) === 1
                && $match[1] === getenv('FLEXCRM_TEST_RUN_ID') && app()->environment('testing'));
    }

    public function run(WireContext $context, Closure $work): mixed
    {
        $db = $this->connection();
        $prefix = 'proxyma.policy.project_defaults.';
        if ($context->companyId === null || $context->companyMode->isSystem()
            || config($prefix.'tenant_account_id') !== $context->accountId
            || config($prefix.'tenant_incarnation') !== $context->incarnation) {
            throw new RuntimeException('AI metering requires a company-scoped context.');
        }

        return $this->runtime->run($db, new ScopeContext(
            'flexcrm', $context->accountId, $context->incarnation, $context->companyId, $context->companyMode,
            [$context->companyId], $context->actorId, $context->activeRoleId, SchemaSearchPath::from(['ai', 'ext', 'pg_temp']),
            activeRoleSlug: $context->activeRoleSlug, scopeGucNoun: 'company',
            binding: new TenantBindingExpectation(
                (string) config($prefix.'tenant_resource_ref'), $context->incarnation, (string) config($prefix.'tenant_recovery_generation'),
            ), statementTimeoutMs: 2000,
        ), $work);
    }
}
