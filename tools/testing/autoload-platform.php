<?php

declare(strict_types=1);

// Load platform FlexCMS\* and ecosystem classes strictly through Composer autoloading (zero spl_autoload_register).
(static function (): void {
    $root = dirname(__DIR__, 2);
    $candidates = [];

    $testAutoload = getenv('TEST_FRAMEWORK_AUTOLOAD');
    if (is_string($testAutoload) && $testAutoload !== '' && is_file($testAutoload)) {
        $candidates[] = $testAutoload;
    }

    $servicePath = getenv('TEST_SERVICE_PATH');
    if (is_string($servicePath) && $servicePath !== '') {
        $resolved = realpath($servicePath) ?: realpath($root.'/'.$servicePath);
        if (is_string($resolved) && is_file($resolved.'/vendor/autoload.php')) {
            $candidates[] = $resolved.'/vendor/autoload.php';
        }
    }

    $candidates[] = $root.'/apps/crm/vendor/autoload.php';
    foreach (glob($root.'/apps/*/vendor/autoload.php') ?: [] as $appAutoload) {
        $candidates[] = $appAutoload;
    }

    foreach ($candidates as $autoload) {
        if (is_file($autoload)) {
            require_once $autoload;

            return;
        }
    }
})();
