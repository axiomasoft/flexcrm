<?php

declare(strict_types=1);

use FlexCMS\Runtime\Bootstrap\AppBootstrap;
use FlexCMS\Runtime\Bootstrap\AppBootstrapConfig;
use FlexCMS\Runtime\Enums\RuntimeTopology;
use FlexCMS\Testing\TestGuardConfig;

return AppBootstrap::create(new AppBootstrapConfig(
    basePath: dirname(__DIR__),
    appId: 'central',
    topology: RuntimeTopology::Distributed,
    errorUrnPrefix: 'urn:flexcrm:error:',
    testGuardPrefix: class_exists(TestGuardConfig::class) ? 'flexcrm' : null,
));
