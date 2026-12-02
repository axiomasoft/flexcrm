<?php

declare(strict_types=1);

use FlexChassis\Runtime\Http\CellBootstrap;
use FlexChassis\Runtime\Http\CellBootstrapConfig;
use FlexChassis\Testing\TestGuardConfig;

if (!class_exists(CellBootstrap::class) || !class_exists(TestGuardConfig::class)) {
    require_once dirname(__DIR__, 3).'/packages/runtime/src/bootstrap.php';
}

return CellBootstrap::create(new CellBootstrapConfig(
    basePath: dirname(__DIR__),
    cellId: 'feed',
    errorUrnPrefix: 'urn:flexcrm:error:',
    configOverrides: ['database.redis.options.prefix' => 'feed_'],
    testGuardPrefix: 'flexcrm',
));
