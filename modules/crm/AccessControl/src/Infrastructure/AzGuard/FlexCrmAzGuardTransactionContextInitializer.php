<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Infrastructure\AzGuard;

use AzGuard\Contracts\Storage\TransactionContextInitializer;
use FlexChassis\Kernel\Database\TenantBindingMismatchException;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Runtime\Tenancy\TenantRefBridge;
use Illuminate\Database\ConnectionInterface;
use PDO;
use Tenant\Exceptions\Context\ContextDenied;
use Tenant\Laravel\Configuration\TenantOptions;

final readonly class FlexCrmAzGuardTransactionContextInitializer implements TransactionContextInitializer
{
    public function __construct(private FlexCrmAccessContext $context, private TenantOptions $options) {}

    public function initialize(ConnectionInterface $connection, ?string $panel = null): void
    {
        $pdo = $connection->getPdo();
        if (($panel !== null && $panel !== 'crm') || !$pdo instanceof PDO
            || !$pdo->inTransaction() || $connection->getDriverName() !== 'pgsql') {
            throw new ContextDenied();
        }
        $claims = $this->context->claims();
        $frame = $claims['frame'];
        $binding = $frame->isolation->binding;
        $route = $frame->resource->route;
        $extensions = $this->extensions($frame->resource->options['transaction_gucs'] ?? []);
        if ($binding === null || !in_array($route['username'] ?? null, ['crm_core_runtime', 'crm_core_worker'], true)
            || $connection->getDatabaseName() !== ($route['database'] ?? null)) {
            throw new TenantBindingMismatchException('The tenant authority route could not be verified.');
        }
        $row = $connection->selectOne(<<<'SQL'
            WITH binding AS MATERIALIZED (
                SELECT 1 FROM public.tenant_binding b
                 WHERE b.singleton AND b.protocol = 'tenant.binding/1' AND b.owner_id = 'tenant-postgres'
                   AND b.resource_ref = ? AND b.incarnation = ? AND b.recovery_generation = ?
                   AND pg_catalog.current_database() = ? AND session_user = ? AND current_user = session_user
                   AND pg_catalog.current_setting('server_version_num')::integer / 10000 = 19
            ), ctx AS MATERIALIZED (
                SELECT pg_catalog.set_config('search_path', ?, true),
                       pg_catalog.set_config('flexcrm.account_id', ?, true),
                       pg_catalog.set_config('flexcrm.company_id', ?, true) AS company_id,
                       pg_catalog.set_config('flexcrm.company_mode', ?, true) AS company_mode,
                       pg_catalog.set_config('flexcrm.actor_id', ?, true) AS actor_id,
                       pg_catalog.set_config('flexcrm.active_role_id', ?, true),
                       pg_catalog.set_config('flexcrm.active_role_slug', ?, true),
                       pg_catalog.set_config('vaulter.tenant_id', ?, true),
                       pg_catalog.set_config('flexcrm.knowkit_tenant_ulid', ?, true),
                       pg_catalog.set_config('flexcrm.actor_crm_company_id', ?, true)
                  FROM binding
            ), visible AS MATERIALIZED (
                SELECT ctx.company_id, org.resolve_visible_companies(ctx.actor_id::uuid, ctx.company_id::uuid, ctx.company_mode) AS ids
                  FROM ctx
            )
            SELECT pg_catalog.set_config('flexcrm.visible_company_ids', ids::text, true) AS visible_companies
              FROM visible WHERE company_id::uuid = ANY(ids)
            SQL, [
                $binding->resourceRef, $binding->incarnation, $frame->recoveryGeneration, $route['database'], $route['username'],
                SchemaSearchPath::from($this->options->effectiveDatabaseSearchPath())->toSetConfigValue(), $claims['account_id'],
                $claims['company_id'], $claims['company_mode'], $claims['actor_id'], $claims['active_role_id'], $claims['active_role_slug'],
                $extensions['vaulter.tenant_id'], $extensions['flexcrm.knowkit_tenant_ulid'], $extensions['flexcrm.actor_crm_company_id'],
            ], false);
        if ($row === null || !is_string($row->visible_companies)) {
            throw new TenantBindingMismatchException('The tenant authority binding or company visibility could not be verified.');
        }
        $this->context->capture($connection);
    }

    private function extensions(array $extensions): array
    {
        $defaults = ['vaulter.tenant_id' => '', 'flexcrm.knowkit_tenant_ulid' => '', 'flexcrm.actor_crm_company_id' => ''];
        if (array_diff_key($extensions, $defaults) !== []) {
            throw new ContextDenied();
        }
        foreach ($extensions as $name => $value) {
            if ($value !== null && (!is_string($value) || !match ($name) {
                'flexcrm.knowkit_tenant_ulid' => preg_match('/\A[0-7][0-9A-HJKMNP-TV-Z]{25}\z/', $value) === 1,
                default => TenantRefBridge::isUuidV7($value),
            })) {
                throw new ContextDenied();
            }
            $defaults[$name] = $value ?? '';
        }

        return $defaults;
    }
}
