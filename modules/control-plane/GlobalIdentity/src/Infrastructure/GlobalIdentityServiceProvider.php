<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure;

use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Server\WireCommandStore;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\GlobalIdentity\Application\Ed25519AssertionIssuer;
use FlexCrm\Modules\GlobalIdentity\Contracts\RevocationProof;
use FlexCrm\Modules\GlobalIdentity\Contracts\SignedIdentityTokens;
use FlexCrm\Modules\GlobalIdentity\Contracts\SigningKeys;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\FortifyServiceProvider;
use Laravel\Sanctum\SanctumServiceProvider;

final class GlobalIdentityServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Cell lockfiles currently omit the module's PSR-4 mapping.
        spl_autoload_register(static function (string $class): void {
            $prefix = 'FlexCrm\\Modules\\GlobalIdentity\\';
            if (str_starts_with($class, $prefix)) {
                $path = dirname(__DIR__).'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
                if (is_file($path)) {
                    require_once $path;
                }
            }
        });
        Fortify::ignoreRoutes();
        $this->app->register(FortifyServiceProvider::class);
        $this->app->register(SanctumServiceProvider::class);
        IdentityAuthBindings::configure($this->app);

        $this->app->singleton(IdentityDatabase::class);
        $this->app->singleton(RevocationProof::class, RedisRevocation::class);
        $this->app->singleton(SigningKeys::class, static fn () => new MountedSigningKeys(
            new FileSecrets((string) config('auth_idp.key_directory')),
        ));
        $this->app->singleton(SignedIdentityTokens::class, static fn (Application $app) => new Ed25519TokenCodec(
            $app->make(SigningKeys::class), $app->make(JcsCanonicalizer::class), (string) config('auth_idp.issuer'),
        ));
        $this->app->singleton(Ed25519AssertionIssuer::class);
        $this->app->singleton(WireCommandStore::class, static fn () => new WireCommandStore('identity', 'cp_identities_wire_commands', true));
        $this->app->singleton(WireProtocol::class, static fn () => new WireProtocol(
            new WireHeaderConfig('FlexCrm', 'control-plane', [
                'control-plane', 'crm-core', 'office-files', 'comms-social', 'ai-gateway', (string) config('auth_idp.wire_edge_issuer'),
            ], signatureSuffix: 'Context-Sig'),
            new MountedWireKeys(new FileSecrets((string) config('auth_idp.wire_key_directory'))),
        ));
    }

    public function boot(): void
    {
        IdentityAuthBindings::boot();
        IdentityRateLimits::register();
        IdentityHttpErrors::register($this->app->make(ExceptionHandler::class));
        $this->loadRoutesFrom($this->app->basePath('routes/auth.php'));
        $this->loadRoutesFrom($this->app->basePath('routes/sanctum.php'));
        $this->loadMigrationsFrom(__DIR__.'/Migrations');
        $this->commands([DeliverPasswordResets::class]);
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command(DeliverPasswordResets::class)->everyMinute();
        });
    }
}
