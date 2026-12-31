<?php

declare(strict_types=1);

use FlexCMS\Runtime\Bootstrap\AppBootstrap;
use FlexCMS\Runtime\Bootstrap\AppBootstrapConfig;
use FlexCMS\Runtime\Enums\RuntimeTopology;
use FlexCMS\Testing\TestGuardConfig;

return AppBootstrap::create(new AppBootstrapConfig(
    basePath: dirname(__DIR__),
    appId: 'messenger',
    topology: RuntimeTopology::Distributed,
    errorUrnPrefix: 'urn:flexcrm:error:',
    // Redis prefix isolated to the messenger cell.
    configOverrides: ['database.redis.options.prefix' => 'comms_'],
    testGuardPrefix: class_exists(TestGuardConfig::class) ? 'flexcrm' : null,
));
