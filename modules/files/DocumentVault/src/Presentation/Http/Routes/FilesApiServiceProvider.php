<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Http\Routes;

use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Runtime\Entitlements\RedisSignedEntitlementGate;
use FlexCrm\Files\Operations\FilesOwnerAdmission;
use FlexCrm\Files\Operations\FilesOwnerCommandRegistry;
use FlexCrm\Modules\DocumentVault\Presentation\Wire\NodeBatchWireController;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

final class FilesApiServiceProvider extends ServiceProvider
{
    public const string DRIVE_FEATURE = 'files.core.enabled';

    /** Resolve also for cached routes. The owner allowlist must not replace Collab's tariff policy. */
    public static function ownerTariff(Application $app): TariffGatePort
    {
        $binding = FilesOwnerCommandRegistry::class.'@'.TariffGatePort::class;
        $app->scopedIf($binding, static function (Application $container): RedisSignedEntitlementGate {
            $directory = getenv('FILES_ENTITLEMENT_KEY_DIR');

            return new RedisSignedEntitlementGate(
                redis: $container->make('redis'),
                hygiene: $container->make(ConnectionHygiene::class),
                secretDir: $container->make('config')->get('files.entitlement_key_directory',
                    $directory === false ? '/run/secrets/files/tariffler-ed25519' : $directory),
                allowedKeyIds: null,
                redisConnection: 'central',
                signaturePrefix: 'flexcrm:entitlement_snapshot:v1:',
                allowedFeatures: [self::DRIVE_FEATURE],
                uncachedFeatures: [self::DRIVE_FEATURE],
            );
        });

        return $app->make($binding);
    }

    public static function registerOwnerRoutes(Router $router): void
    {
        foreach (FilesOwnerCommandRegistry::ROUTES as $path => $operation) {
            $router->post($path, [FilesOwnerAdmission::class, 'dispatch'])->name($operation);
        }
    }

    public function boot(Router $router): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }

        FilesApiRoutes::register($router);
        $router->post(NodeBatchWireController::ACL_PATH, [NodeBatchWireController::class, 'evaluate'])
            ->middleware('api')->name(NodeBatchWireController::ACL_OPERATION);
        $router->post(NodeBatchWireController::EXISTS_PATH, [NodeBatchWireController::class, 'exists'])
            ->middleware('api')->name(NodeBatchWireController::EXISTS_OPERATION);
    }
}
