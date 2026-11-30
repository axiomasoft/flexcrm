<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2).'/runtime/src/bootstrap.php';

$cell = getenv('TEST_SERVICE_PATH');
if (is_string($cell) && $cell !== '') {
    $path = realpath($cell);
    if ($path === false || !is_file($path.'/service.json')) {
        $path = realpath(dirname(__DIR__, 3).'/'.$cell);
    }
    if ($path === false || !is_file($path.'/service.json')) {
        throw new RuntimeException('TEST_SERVICE_PATH must identify a service.');
    }
    $cell = $path;
    putenv('TEST_SERVICE_PATH='.$cell);
}

$testAutoload = getenv('TEST_FRAMEWORK_AUTOLOAD');
if ($testAutoload !== false && $testAutoload !== '') {
    require_once $testAutoload;
} elseif (is_string($cell) && is_file($cell.'/vendor/autoload.php')) {
    require_once $cell.'/vendor/autoload.php';
}
