<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Tests\Integration;

use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Testing\LaravelDestructiveGuard;
use FlexChassis\Testing\ServiceComponentTestCase;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\DatabaseManager;

abstract class NotificationDatabaseTestCase extends ServiceComponentTestCase
{
    protected function scope(?string $actor, string $account = '00000000-0000-7000-8000-000000000001'): ScopeContext
    {
        $binding = $this->runtimeConnection()->selectOne(
            'SELECT protocol, owner_id, resource_ref, incarnation, recovery_generation FROM public.tenant_binding WHERE singleton');
        self::assertNotNull($binding);
        $company = $actor === null ? null : '00000000-0000-7000-8000-000000000004';
        $role = $actor === null ? null : '00000000-0000-7000-8000-000000000006';

        return new ScopeContext('flexcrm', $account, $binding->incarnation, $company,
            $actor === null ? ScopeMode::System : ScopeMode::Scoped, $company === null ? [] : [$company],
            $actor, $role, SchemaSearchPath::from(['comms', 'social', 'audit', 'integration', 'ext', 'pg_temp']),
            scopeGucNoun: 'company', binding: new TenantBindingExpectation(
                $binding->resource_ref, $binding->incarnation, $binding->recovery_generation, $binding->protocol, $binding->owner_id,
            ));
    }

    protected function workerDatabase(): DatabaseManager
    {
        $role = 'comms_social_worker';
        $password = getenv('FLEXCRM_DB_PASSWORD_COMMS_SOCIAL_WORKER');
        self::assertIsString($password, 'Set FLEXCRM_DB_PASSWORD_COMMS_SOCIAL_WORKER for the isolated test database.');
        $config = $this->runtimeConnection()->getConfig();
        unset($config['name'], $config['url']);
        $config = array_replace($config, ['username' => $role, 'password' => $password]);
        $container = new Container();
        $container->instance('config', new Repository(['database' => ['connections' => ['pgsql' => $config]]]));
        $manager = new DatabaseManager($container, new ConnectionFactory($container));
        $this->app->make(LaravelDestructiveGuard::class)->assertOwned($manager->connection('pgsql'));

        return $manager;
    }
}
