<?php

declare(strict_types=1);

use Flex\Kernel\Runtime\RuntimeTopology;
use Flex\Runtime\Bootstrap\AppBootstrap;
use Flex\Runtime\Bootstrap\AppBootstrapConfig;
use Flex\Testing\TestGuardConfig;

return AppBootstrap::create(new AppBootstrapConfig(
    basePath: dirname(__DIR__),
    appId: 'messenger',
    topology: RuntimeTopology::Distributed,
    errorUrnPrefix: 'urn:flexcrm:error:',
    testGuardPrefix: class_exists(TestGuardConfig::class) ? 'flexcrm' : null,
));
