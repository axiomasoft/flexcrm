<?php

declare(strict_types=1);

use Flex\Kernel\Runtime\RuntimeTopology;
use Flex\Runtime\Bootstrap\AppBootstrap;
use Flex\Runtime\Bootstrap\AppBootstrapConfig;
use Flex\Testing\TestGuardConfig;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;

return AppBootstrap::create(new AppBootstrapConfig(
    basePath: dirname(__DIR__),
    appId: 'messenger',
    topology: RuntimeTopology::Distributed,
    errorUrnPrefix: 'urn:flexcrm:error:',
    testGuardPrefix: class_exists(TestGuardConfig::class) ? 'flexcrm' : null,
    configurators: [static function (Application $app): void {
        // ProvisionTenantCommand publishes the messenger entitlement snapshot under this prefix.
        $app->afterBootstrapping(LoadConfiguration::class, static function (Application $host): void {
            $host->make(Repository::class)->set('database.redis.options.prefix', 'comms_');
        });
    }],
));
