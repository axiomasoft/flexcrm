<?php

declare(strict_types=1);

namespace App\Tenancy;

use FlexChassis\Kernel\Database\IsolationLevel;
use FlexChassis\Kernel\Database\TenantBindingMismatchException;
use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Runtime\Tenancy\ActiveScopeFrame;
use FlexChassis\Runtime\Tenancy\RecoveryGenerationFence;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexChassis\Wire\Server\WireCall;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use PDO;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Exceptions\Context\ContextDenied;
use Tenant\Laravel\Configuration\TenantOptions;

final readonly class FlexCrmTenantSqlTransaction
{
    public function __construct(
        private Container $app,
        private DatabaseManager $database,
        private TenantRuntime $runtime,
        private TenantSqlGuard $guard,
        private TenantOptions $options,
    ) {}

    public function run(callable $fn, ?IsolationLevel $isolation = null): mixed
    {
        $context = $this->runtime->current()->context;
        $scope = $this->app->bound(OrgScopeFacility::ACTIVE) ? $this->app->make(OrgScopeFacility::ACTIVE) : null;
        if (!$scope instanceof ActiveScopeFrame || $context != $scope->isolation
            || !UuidV7::isValid($context->identity->id)) {
            throw new ContextDenied();
        }

        $connection = $this->database->connection('tenant');
        $request = $this->app->bound('request') ? $this->app->make('request') : null;
        $call = $request instanceof Request ? $request->attributes->get(WireCall::class) : null;
        if ($call instanceof WireCall) {
            $work = $fn;
            $fn = static function ($db) use ($call, $work): mixed {
                $db->scalar("SELECT pg_catalog.set_config('statement_timeout', ?, true)",
                    [(string) $call->deadline->statementTimeoutMs()], false);
                $result = $work($db);
                if ($db->transactionLevel() === 1) {
                    $db->scalar("SELECT pg_catalog.set_config('statement_timeout', ?, true)",
                        [(string) $call->deadline->statementTimeoutMs()], false);
                }

                return $result;
            };
        }

        $activeContext = $this->guard->activeContextOrNull($connection);
        if ($activeContext !== null) {
            $nestedContext = $this->buildScopeContext($scope, $activeContext->visibleScopeIds);

            return TenantSqlTransaction::run(
                $connection,
                $nestedContext,
                static fn (): mixed => $fn($connection),
                $isolation,
            );
        }

        return TenantSqlTransaction::run(
            $connection,
            null,
            fn (ConnectionInterface $db, ScopeContext $ctx): mixed => $this->guard->within($connection, $ctx, static fn (): mixed => $fn($connection)),
            $isolation,
            customInitializer: fn (PDO $pdo): array => $this->initialize($pdo, $scope),
        );
    }

    /**
     * @return array{context: ScopeContext, backendPid: int}
     */
    private function initialize(PDO $pdo, ActiveScopeFrame $frame): array
    {
        $binding = $frame->isolation->binding;
        $scope = OrgScopeExtensionDecoder::requiredScope($frame->isolation);
        $path = SchemaSearchPath::from($this->options->effectiveDatabaseSearchPath());
        $route = $frame->resource->route;
        $extensions = $this->extensionGucs($frame);
        $account = $frame->isolation->identity->id;

        $statement = $pdo->prepare(<<<'SQL'
            WITH binding AS MATERIALIZED (
                SELECT b.recovery_generation
                  FROM public.tenant_binding b
                 WHERE b.singleton AND b.protocol = 'tenant.binding/1' AND b.owner_id = 'tenant-postgres'
                   AND b.resource_ref = ? AND b.incarnation = ?
                   AND pg_catalog.current_database() = ? AND session_user = ? AND current_user = session_user
                   AND CAST(pg_catalog.current_setting('server_version_num') AS integer) / 10000 = 19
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
                  FROM binding WHERE recovery_generation = ?
            ), visibility AS MATERIALIZED (
                SELECT org.resolve_visible_companies(
                    CAST(ctx.actor_id AS uuid), CAST(ctx.company_id AS uuid), ctx.company_mode
                ) AS company_ids
                  FROM ctx
            )
            SELECT (SELECT recovery_generation FROM binding) AS recovery_generation,
                   pg_catalog.pg_backend_pid() AS backend_pid,
                   (SELECT pg_catalog.set_config('flexcrm.visible_company_ids',
                        COALESCE(CAST(company_ids AS text), '{}'), true) FROM visibility) AS visible_company_ids
            SQL);
        if ($statement === false || !$statement->execute([
            $binding->resourceRef, $binding->incarnation, $route['database'], $route['username'],
            $path->toSetConfigValue(), $account, $scope['companyId'], $scope['companyMode'],
            $scope['actorId'], $scope['activeRoleId'], $scope['activeRoleSlug'],
            $extensions['vaulter.tenant_id'] ?? '', $extensions['flexcrm.knowkit_tenant_ulid'] ?? '',
            $extensions['flexcrm.actor_crm_company_id'] ?? '', $frame->recoveryGeneration,
        ]) || !is_array($row = $statement->fetch(PDO::FETCH_ASSOC)) || $row['recovery_generation'] === null) {
            throw new TenantBindingMismatchException('Tenant transaction binding could not be verified.');
        }

        RecoveryGenerationFence::assertMatches($frame->recoveryGeneration, $row['recovery_generation']);
        $visible = $row['visible_company_ids'];
        $ids = is_string($visible) && $visible !== '{}' ? explode(',', substr($visible, 1, -1)) : [];
        if (!in_array($scope['companyId'], $ids, true) || array_filter($ids, UuidV7::isValid(...)) !== $ids) {
            throw new ContextDenied();
        }

        $rawPid = $row['backend_pid'] ?? null;
        if (is_int($rawPid) && $rawPid >= 1) {
            $backendPid = $rawPid;
        } elseif (is_string($rawPid) && ctype_digit($rawPid) && (int) $rawPid >= 1) {
            $backendPid = (int) $rawPid;
        } elseif (!array_key_exists('backend_pid', $row)) {
            $backendPid = max(1, spl_object_id($pdo));
        } else {
            $backendPid = 0;
        }

        return [
            'context' => $this->buildScopeContext($frame, $ids, $path, $extensions, $scope),
            'backendPid' => $backendPid,
        ];
    }

    /**
     * @param list<string> $visibleIds
     * @param array<string, ?string>|null $extensions
     * @param array{companyId: string, companyMode: string, actorId: string, activeRoleId: string, activeRoleSlug: string}|null $decodedScope
     */
    private function buildScopeContext(
        ActiveScopeFrame $frame,
        array $visibleIds,
        ?SchemaSearchPath $path = null,
        ?array $extensions = null,
        ?array $decodedScope = null,
    ): ScopeContext {
        $binding = $frame->isolation->binding;
        $scope = $decodedScope ?? OrgScopeExtensionDecoder::requiredScope($frame->isolation);
        $resolvedPath = $path ?? SchemaSearchPath::from($this->options->effectiveDatabaseSearchPath());
        $resolvedExtensions = $extensions ?? $this->extensionGucs($frame);

        return new ScopeContext(
            gucPrefix: 'flexcrm',
            accountId: $frame->isolation->identity->id,
            incarnation: $binding->incarnation,
            scopeId: $scope['companyId'],
            scopeMode: ScopeMode::from($scope['companyMode']),
            visibleScopeIds: $visibleIds,
            actorId: $scope['actorId'],
            activeRoleId: $scope['activeRoleId'],
            searchPath: $resolvedPath,
            extensionGucs: $resolvedExtensions,
            activeRoleSlug: $scope['activeRoleSlug'],
            scopeGucNoun: 'company',
            binding: new TenantBindingExpectation($binding->resourceRef, $binding->incarnation, $frame->recoveryGeneration),
        );
    }

    /** @return array<string, ?string> */
    private function extensionGucs(ActiveScopeFrame $frame): array
    {
        $values = $frame->resource->options['transaction_gucs'] ?? [];
        if (!is_array($values) || array_diff(array_keys($values), [
            'vaulter.tenant_id', 'flexcrm.knowkit_tenant_ulid', 'flexcrm.actor_crm_company_id',
        ]) !== []) {
            throw new ContextDenied();
        }
        foreach ($values as $name => $value) {
            if ($value === null) {
                continue;
            }
            if (!is_string($value) || !match ($name) {
                'flexcrm.knowkit_tenant_ulid' => preg_match('/\A[0-7][0-9A-HJKMNP-TV-Z]{25}\z/', $value) === 1,
                default => UuidV7::isValid($value),
            }) {
                throw new ContextDenied();
            }
        }

        return $values;
    }
}
