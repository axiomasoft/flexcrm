<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Infrastructure;

use FlexChassis\Wire\Client\CurlWireTransport;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Verticals\Construction\Application\Actions\SubmitExternalPackageAction;
use FlexCrm\Verticals\Construction\Application\SubmitExternalPackageHandler;
use FlexCrm\Verticals\Construction\Contracts\ConstructionQueries;
use FlexCrm\Verticals\Construction\Contracts\IntercompanyMirror;
use FlexCrm\Verticals\Construction\Contracts\KsActSigner;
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
        $this->app->bind(ConstructionQueries::class, ConstructionRepository::class);
        $this->app->bind(IntercompanyMirror::class, ConstructionMirrorRepository::class);
        $this->app->bind(KsActSigner::class, VaulterObjectDriveAdapter::class);
        $this->app->bind(SubmitExternalPackageAction::class, self::makeSubmitExternalPackageAction(...));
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

    private static function makeSubmitExternalPackageAction(object $app): SubmitExternalPackageAction
    {
        return new SubmitExternalPackageAction(static function (
            string $accountId,
            string $companyId,
            string $ks2ActId,
            string $recipientParticipantId,
            object $ctx,
        ) use ($app): array {
            $loader = $app->make('construction.signed_package_loader');
            $package = $loader($accountId, $companyId, $ks2ActId, $recipientParticipantId, $ctx);
            return $app->make(SubmitExternalPackageHandler::class)->dispatchSignedPackage(
                $package['wire_context'],
                $package['submission_id'],
                $package['blob_ref'],
                $package['payload'],
                $package['signature'],
                (bool) ($package['already_queued'] ?? false),
            );
        });
    }
}
