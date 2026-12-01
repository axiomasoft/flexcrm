<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Infrastructure;

use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\ExternalEgress\Contracts\WebhookEgressPort;
use FlexCrm\Modules\ExternalEgress\Infrastructure\Proxyma\WebhookProxymaTransport;
use FlexCrm\Modules\ExternalEgress\Infrastructure\Proxyma\WebhookProxymaWireEndpoint;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Proxyma\Contracts\Authorization\Authorizer;
use Proxyma\Contracts\Authorization\TenantContextResolver;
use Proxyma\Contracts\Execution\PhysicalTransport;

final class ExternalEgressServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(WireProtocol::class, static fn () => new WireProtocol(new WireHeaderConfig('FlexCrm', 'ai'),
            new MountedWireKeys(new FileSecrets((string) config('proxyma.policy.project_defaults.wire_key_directory')))));
        $this->app->bind(WebhookEgressPort::class, WebhookProxymaTransport::class);
        $this->app->bind(WebhookProxymaWireEndpoint::class, WebhookProxymaTransport::wireEndpoint(...));
        $this->app->bind(Authorizer::class, WebhookProxymaTransport::authorization(...));
        $this->app->bind(TenantContextResolver::class, WebhookProxymaTransport::authorization(...));
        $this->app->bind(PhysicalTransport::class, WebhookProxymaTransport::physical(...));

        $this->app->afterResolving('db', static function (DatabaseManager $manager, Application $app): void {
            $config = $app['config']->get('database.connections.pgsql');
            $app['config']->set('database.connections.tenant_ai_pxm', array_replace($config, [
                'search_path' => 'ai_pxm,ext,pg_temp', 'read' => null, 'write' => null,
            ]));
            $manager->extend('tenant_ai_pxm', static fn (array $resolved, string $name) =>
                WebhookProxymaTransport::connection($app, $resolved, $name));
        });
    }

    public function boot(Router $router): void
    {
        if (config('packman.schema.auto_load_migrations') !== false) {
            throw new \RuntimeException('Proxyma requires host-managed migrations.');
        }
        if (!$this->app->routesAreCached()) {
            $router->post('/internal/v1/proxyma/deliver-webhook',
                'FlexCrm\\Modules\\ExternalEgress\\Presentation\\Wire\\DeliverWebhookWireController')
                ->name('ai.proxyma.deliver_webhook');
        }
    }
}
