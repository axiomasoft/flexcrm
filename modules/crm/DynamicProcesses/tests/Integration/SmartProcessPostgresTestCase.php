<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Tests\Integration;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\Entitlements\EntitlementDecision;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\AccessControl\Contracts\DynamicPermissionRegistrarPort;
use FlexCrm\Modules\AccessControl\Contracts\FieldPolicyEnforcerPort;
use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;
use FlexCrm\Modules\AccessControl\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\AccessControl\Infrastructure\Fls\AntiOracleQueryAstGuard;
use FlexCrm\Modules\AccessControl\Infrastructure\Fls\FieldPolicyEnforcer;
use FlexCrm\Modules\AccessControl\Infrastructure\Repositories\PgDynamicPermissionRegistrar;
use FlexCrm\Modules\DynamicProcesses\Application\SmartProcess\Ports\SmartProcessEvents;
use FlexCrm\Modules\DynamicProcesses\Infrastructure\Providers\DynamicProcessesServiceProvider;
use FlexCrm\Modules\DynamicProcesses\Infrastructure\Providers\SmartProcessesServiceProvider;
use FlexCrm\Modules\Tasks\Application\SavedView\SavedViewVisibilityPort;
use FlexCrm\Modules\Tasks\Application\SavedView\Services\SavedViewQueryCompiler;
use FlexCrm\Modules\Tasks\Application\SavedView\Services\SavedViewRowScope;
use FlexCrm\Modules\Tasks\Contracts\SavedViewCompilerPort;
use FlexCrm\Modules\Tasks\Contracts\WakeupPort;
use FlexCrm\Modules\Tasks\Domain\SavedView\SavedViewVisibility;
use FlexCrm\Modules\Tasks\Infrastructure\Wakeup\Repositories\PgWakeupRepository;
use FlexCrm\Modules\Tasks\Tests\Integration\TasksCorePostgresTestCase;
use Illuminate\Database\PostgresConnection;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

require_once dirname(__DIR__).'/Unit/bootstrap.php';
require_once dirname(__DIR__, 3).'/Tasks/tests/Integration/TasksCorePostgresTestCase.php';

abstract class SmartProcessPostgresTestCase extends TasksCorePostgresTestCase
{
    protected Application $app;
    protected string $activeRole = 'super_admin';
    protected bool $featureEnabled = true;
    protected ?string $limit = null;
    protected array $extraCompanies = [];
    protected const string BASE = '/api/v1/smart-processes';

    protected function setUp(): void
    {
        parent::setUp();
        (new StateMachineSqlGuard())->protectConnection($this->runtime, ['tasks.proc_records' => ['stage_id']]);
        $this->app = new Application(dirname(__DIR__, 5).'/apps/crm');
        (new DynamicProcessesServiceProvider($this->app))->register();
        (new SmartProcessesServiceProvider($this->app))->register();

        [$database] = $this->services($this->actor);
        $fields = new FieldPolicyEnforcer(new AntiOracleQueryAstGuard());
        $access = $this->createStub(AccessPipelinePort::class);
        $access->method('prepare')->willReturnCallback(function (
            string $permission, array $schema, ?string $feature, ?array $input, array $query, ?array $facts
        ) use ($fields): PreparedAuthorization {
            self::assertSame(0, $this->runtime->transactionLevel());
            self::assertNull($feature);
            if ($this->activeRole === 'observer' && (!str_ends_with($permission, '.view')
                || ($facts !== null && ($facts['owner_id'] ?? null) !== $this->actor))) {
                throw new WireError('authorization_denied', 403, 'The fixture role only has view permission.');
            }
            $policy = ResolvedFieldPolicy::resolve($schema, ['default_mode' => 'read_write']);
            if ($input !== null) {
                $fields->assertWrite($policy, $input);
            }

            return new PreparedAuthorization($this->runtime, $this->account, $this->company, $this->actor, 'user', $this->actor,
                $this->roleId, $this->activeRole, $this->actor, $this->roleId, 1, 1, 1, 1, 1, 1,
                $permission, $policy, dataScope: $this->activeRole === 'observer' ? 'own' : 'company',
                companyScopeIds: [$this->company], mutation: $input !== null);
        });
        $access->method('execute')->willReturnCallback(fn (PreparedAuthorization $auth, callable $work) =>
            $this->tenantTx($this->runtime, $work));
        $tariff = $this->createStub(TariffGatePort::class);
        $tariff->method('withinRequest')->willReturnCallback(static fn (callable $work): mixed => $work($tariff));
        $tariff->method('requireFeature')->willReturnCallback(function (string $account, string $feature): EntitlementDecision {
            self::assertSame(0, $this->runtime->transactionLevel());
            self::assertSame($this->account, $account);
            self::assertContains($feature, ['attributes.entities.custom_create', 'tasks.dynamic_workflows']);
            if ($feature === 'attributes.entities.custom_create' && !$this->featureEnabled) {
                throw new WireError('tariff_feature_disabled', 403, 'The fixture plan disables Smart Processes.');
            }

            return new EntitlementDecision(1, false);
        });
        $tariff->method('limitFor')->willReturnCallback(function (string $account, string $key): ?string {
            self::assertSame(0, $this->runtime->transactionLevel());
            self::assertSame($this->account, $account);
            self::assertSame('attributes.entities.custom_create', $key);

            return $this->limit;
        });
        $visibility = $this->createStub(SavedViewVisibilityPort::class);
        $visibility->method('resolve')->willReturn(new SavedViewVisibility());
        $this->app->instance(SavedViewCompilerPort::class, new SavedViewQueryCompiler(new AntiOracleQueryAstGuard(), new SavedViewRowScope(), $visibility));
        $this->app->instance(ScopedDatabasePort::class, $database);
        $this->app->instance(AccessPipelinePort::class, $access);
        $this->app->bind(DynamicPermissionRegistrarPort::class, PgDynamicPermissionRegistrar::class);
        $this->app->instance(FieldPolicyEnforcerPort::class, $fields);
        $this->app->instance(TariffGatePort::class, $tariff);
        $this->app->instance(WakeupPort::class, new PgWakeupRepository());
        $this->app->instance(SmartProcessEvents::class, $this->createStub(SmartProcessEvents::class));

        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->app);
        Route::prefix('api')->group($this->app->basePath('routes/api.php'));
        foreach ($this->app->make(Router::class)->getRoutes() as $route) {
            $route->withoutMiddleware(['throttle:api-read', 'throttle:api-write']);
        }
    }

    protected function dispatch(string $method, string $path, array $body = []): Response
    {
        $request = Request::create(self::BASE.$path, $method, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            content: json_encode((object) $body, JSON_THROW_ON_ERROR));
        $this->app->instance('request', $request);
        Facade::clearResolvedInstance('request');

        return $this->app->make(Router::class)->dispatch($request);
    }

    protected function data(Response $response, int $status): array
    {
        self::assertSame($status, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];
    }

    protected function createEntity(string $slug, array $fields = [], array $extra = []): array
    {
        return $this->data($this->dispatch('POST', '/entities', ['slug' => $slug, 'name' => $slug, 'fields' => $fields] + $extra), 201);
    }

    protected function projectionCounts(string $owner): array
    {
        return $this->tenantTx($this->runtime, fn (PostgresConnection $db): array => array_map(
            fn (string $type): int => $db->table('tasks.proc_idx_'.$type)->where('company_id', $this->company)->where('owner_id', $owner)->count(),
            ['text', 'num', 'ts', 'uuid'],
        ));
    }

    protected function tearDown(): void
    {
        if (isset($this->runtime, $this->company)) {
            foreach ([$this->company, ...$this->extraCompanies] as $company) {
                $this->tenantTx($this->runtime, static function (PostgresConnection $db) use ($company): void {
                    foreach (['proc_records', 'proc_custom_entities', 'proc_field_schemas'] as $table) {
                        $db->table('tasks.'.$table)->where('company_id', $company)->delete();
                    }
                }, company: $company);
                $this->admin->table('access.acc_quota_counters')->where('company_id', $company)->delete();
            }
            $this->admin->table('access.azg_permissions')->where('panel', 'crm')->where('tenant_id', $this->account)->delete();
        }
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        parent::tearDown();
    }
}
