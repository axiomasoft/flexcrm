<?php

declare(strict_types=1);

use Flex\Runtime\Bootstrap\AppBootstrap;
use Flex\Runtime\Bootstrap\AppBootstrapConfig;
use Flex\Runtime\Enums\RuntimeTopology;
use Flex\Testing\TestGuardConfig;

return AppBootstrap::create(new AppBootstrapConfig(
    basePath: dirname(__DIR__),
    appId: 'feed',
    topology: RuntimeTopology::Distributed,
    errorUrnPrefix: 'urn:flexcrm:error:',
    configOverrides: ['database.redis.options.prefix' => 'feed_'],
    testGuardPrefix: class_exists(TestGuardConfig::class) ? 'flexcrm' : null,
));
