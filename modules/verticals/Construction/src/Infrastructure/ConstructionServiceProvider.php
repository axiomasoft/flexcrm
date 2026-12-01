<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Infrastructure;

use FlexChassis\Wire\Client\CurlWireTransport;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Verticals\Construction\Contracts\ConstructionQueryPort;
use FlexCrm\Verticals\Construction\Contracts\IntercompanyMirrorPort;
use FlexCrm\Verticals\Construction\Contracts\KsActSigningPort;
use FlexCrm\Verticals\Construction\Domain\ConstructionVerticalModule;
use FlexCrm\Verticals\Construction\Infrastructure\Eloquent\ConstructionMirrorRepository;
use FlexCrm\Verticals\Construction\Infrastructure\Eloquent\ConstructionRepository;
use FlexCrm\Verticals\Construction\Infrastructure\Smeta\AiGatewaySmetaWireClient;
use FlexCrm\Verticals\Construction\Infrastructure\Smeta\ConstructionCatalogMountClient;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;

final class ConstructionServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->when([AiGatewaySmetaWireClient::class, ConstructionCatalogMountClient::class])
            ->needs(WireClient::class)->give(static fn ($app): WireClient => new WireClient(
                $app->make(WireProtocol::class),
                new CurlWireTransport(['ai' => (string) config('verticals.ai_wire_origin')], curl_init(...), curl_exec(...)),
                $app->make(DatabaseManager::class)->getConnections(...),
            ));
        $this->app->bind(ConstructionQueryPort::class, ConstructionRepository::class);
        $this->app->bind(IntercompanyMirrorPort::class, ConstructionMirrorRepository::class);
        $this->app->bind(KsActSigningPort::class, VaulterObjectDriveAdapter::class);
        $manifests = $this->app['config']->get('verticals.manifests', []);
        if (!in_array('construction', array_column($manifests, 'slug'), true)) {
            $manifests[] = ConstructionVerticalModule::metadata();
            $this->app['config']->set('verticals.manifests', $manifests);
        }
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../Presentation/Http/Routes/api.php');
    }
}
