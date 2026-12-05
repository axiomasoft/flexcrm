<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Infrastructure;

use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\ExternalEgress\Contracts\{GovernedEgress, SubmissionReconciler, UkepSignatureVerifier, WebhookEgress};
use FlexCrm\Modules\ExternalEgress\Domain\{LlmSseProxymaProhibition, ProviderRoutePolicy, WebhookDestinationPolicy};
use FlexCrm\Modules\ExternalEgress\Infrastructure\Proxyma\{FlexCrmEgressExtensionProvider, WebhookProxymaTransport, WebhookProxymaWireEndpoint};
use FlexCrm\Modules\ExternalEgress\Infrastructure\Ukep\DetachedCadesVerifier;
use FlexCrm\Modules\ExternalEgress\Presentation\Wire\{DeliverWebhookWireController, ProxymaWireController};
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Proxyma\Configuration\ProxymaOptions;
use Proxyma\Contracts\Authorization\{Authorizer, TenantContextResolver};
use Proxyma\Contracts\Execution\PhysicalTransport;
use Proxyma\Infrastructure\Http\PhysicalHttpTransport;

final class ExternalEgressServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $wire = static fn (string $signature = 'Signature', string $scopeId = 'scope_id', string $scopeMode = 'scope_mode', bool $requireReadReplayProtection = true) => new WireProtocol(
            new WireHeaderConfig('FlexCrm', 'ai', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central', $signature, $scopeId, $scopeMode),
            new MountedWireKeys(new FileSecrets((string) config('proxyma.policy.project_defaults.wire_key_directory'))),
            requireReadReplayProtection: $requireReadReplayProtection);
        $this->app->bind(WireProtocol::class, static fn () => $wire());
        $this->app->when(WebhookProxymaWireEndpoint::class)->needs(WireProtocol::class)->give(static fn () => $wire('Context-Sig', 'company_id', 'company_mode'));
        // The Construction controller claims every nonce in Redis before invoking its read or mutation handler.
        $this->app->when(ProxymaWireController::class)->needs(WireProtocol::class)->give(static fn () => $wire('Context-Sig', requireReadReplayProtection: false));
        $this->app->bind(WebhookEgress::class, WebhookProxymaTransport::class);
        $this->app->bind(GovernedEgress::class, FlexCrmEgressExtensionProvider::class);
        $this->app->bind(SubmissionReconciler::class, FlexCrmEgressExtensionProvider::class);
        $this->app->when(FlexCrmEgressExtensionProvider::class)->needs(PhysicalTransport::class)->give(PhysicalHttpTransport::class);
        $prefix = 'proxyma.policy.project_defaults.';
        $this->app->bind(UkepSignatureVerifier::class, static fn () => new DetachedCadesVerifier((string) config($prefix.'ukep_verifier')));
        $this->app->bind(ProviderRoutePolicy::class, static fn ($app) => new ProviderRoutePolicy(
            config($prefix.'construction_routes', []), $app->make(WebhookDestinationPolicy::class)));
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
        ProxymaOptions::fromArray(config('proxyma'));
        LlmSseProxymaProhibition::assertEnabled(config('proxyma.policy.project_defaults'));
        $this->registerWireRoutes($router);
    }

    private function registerWireRoutes(Router $router): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }
        foreach (ProxymaWireController::OPERATIONS as $path => $operation) {
            $router->post(ProxymaWireController::PATH.$path, ProxymaWireController::class)->name('ai.proxyma.'.$operation);
        }
        $router->post(WebhookProxymaWireEndpoint::PATH, DeliverWebhookWireController::class)
            ->name(WebhookProxymaWireEndpoint::OPERATION);
    }
}
