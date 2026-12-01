<?php

declare(strict_types=1);

$root = dirname(__DIR__, 4);
$autoload = getenv('FLEXCRM_FEED_TEST_AUTOLOAD') ?: $root.'/apps/comms/vendor/autoload.php';
$loader = require $autoload;
$loader->addPsr4('FlexCrm\\Modules\\Feed\\', dirname(__DIR__).'/src');
require_once $root.'/packages/runtime/src/bootstrap.php';
