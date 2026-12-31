<?php

declare(strict_types=1);

$root = dirname(__DIR__, 5);
$autoload = getenv('FILES_TEST_AUTOLOAD') ?: $root.'/apps/files/vendor/autoload.php';
require_once $autoload;
require_once $root.'/tools/testing/autoload-platform.php';
require_once $root.'/apps/files/bootstrap/providers.php';
require_once __DIR__.'/FilesTestScope.php';
require_once __DIR__.'/VaultDatabaseFixture.php';
