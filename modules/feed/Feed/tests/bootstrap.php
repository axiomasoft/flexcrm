<?php

declare(strict_types=1);

$root = dirname(__DIR__, 4);
$autoload = getenv('FLEXCRM_FEED_TEST_AUTOLOAD') ?: $root.'/apps/feed/vendor/autoload.php';
$loader = require $autoload;
require_once $root.'/tools/testing/bootstrap.php';
$loader->addPsr4('FlexCrm\\Modules\\Feed\\', dirname(__DIR__).'/src');
require_once $root.'/tools/testing/autoload-platform.php';
$loader->addPsr4('FlexCrm\\Modules\\Tasks\\', $root.'/modules/crm/Tasks/src');
$loader->addPsr4('FlexCrm\Modules\Organization\\', $root.'/modules/crm/Organization/src');
$loader->addPsr4('App\\Tenancy\\', $root.'/apps/crm/app/Tenancy', true);
