<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Infrastructure;

use ControLLM\Laravel\ControLLMServiceProvider;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\AiMetering\Application\Ports\CreditReservations;
use FlexCrm\Modules\AiMetering\Application\Ports\CreditSettlement;
use FlexCrm\Modules\AiMetering\Application\Ports\MeteringLedger;
use FlexCrm\Modules\AiMetering\Application\Ports\RateCards;
use FlexCrm\Modules\AiMetering\Application\Ports\WireNonceStore;
use FlexCrm\Modules\AiMetering\Infrastructure\Repositories\PostgresMeteringLedger;
use FlexCrm\Modules\AiMetering\Infrastructure\Repositories\PostgresRateCards;
use FlexCrm\Modules\AiMetering\Infrastructure\Repositories\RedisWireNonceStore;
use FlexCrm\Modules\AiMetering\Infrastructure\Repositories\TarifflerCreditsRepository;
use FlexCrm\Modules\AiMetering\Infrastructure\Repositories\TarifflerSettlementRepository;
use FlexCrm\Modules\AiMetering\Presentation\Wire\AiMeteringWireController;
use FlexCrm\Modules\AiMetering\Presentation\Console\SweepReservations;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use LogicException;
use Packman\Plugins\Laravel\ExtensionRegistrar;

final class AiMeteringServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if ($this->app['config']->get('packman.schema.auto_load_migrations') !== false) {
            throw new LogicException('AI metering requires host-managed migrations.');
        }

        $this->app->register(ControLLMServiceProvider::class);
        ExtensionRegistrar::builtInFor($this->app, AiCreditsTarifflerPlugin::class);
        $this->app->bind(MeteringLedger::class, PostgresMeteringLedger::class);
        $this->app->bind(RateCards::class, PostgresRateCards::class);
        $this->app->bind(CreditReservations::class, TarifflerCreditsRepository::class);
        $this->app->bind(CreditSettlement::class, TarifflerSettlementRepository::class);
        $this->app->bind(WireNonceStore::class, RedisWireNonceStore::class);
        // Other Central Wire surfaces use a different signature header.
        $this->app->when(AiMeteringWireController::class)->needs(WireProtocol::class)->give(
            static fn () => new WireProtocol(new WireHeaderConfig('FlexCrm', 'central', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central'),
                new MountedWireKeys(new FileSecrets((string) config('controllm.wire_key_directory')))),
        );
    }

    public function boot(Router $router, Application $app): void
    {
        $this->registerWireRoutes($router, $app);
        if ($this->app->runningInConsole()) {
            $this->commands([SweepReservations::class]);
        }
        $this->scheduleSweeper();
    }

    private function registerWireRoutes(Router $router, Application $app): void
    {
        if ($app->routesAreCached()) {
            return;
        }
        foreach (array_keys(AiMeteringWireController::OPERATIONS) as $operation) {
            $router->post(AiMeteringWireController::PREFIX.$operation, AiMeteringWireController::class)
                ->name('cp.ai_metering.'.str_replace('-', '_', $operation));
        }
    }

    private function scheduleSweeper(): void
    {
        if ($this->app['config']->get('database.connections.central.username') !== 'cp_worker') {
            return;
        }
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('ai-metering:sweep-reservations')->everyTenSeconds();
        });
    }
}
