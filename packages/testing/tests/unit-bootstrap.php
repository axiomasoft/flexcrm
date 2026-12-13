<?php

declare(strict_types=1);

ini_set('memory_limit', '512M');

require __DIR__.'/bootstrap.php';

(static function (): void {
    $root = dirname(__DIR__, 3);
    foreach (glob($root.'/apps/*/vendor/autoload.php') ?: [] as $autoload) {
        require_once $autoload;
    }

    // The tools-only CI job maps chassis classes, but omits their eager aliases.
    foreach (glob($root.'/packages/*/composer.json') ?: [] as $manifest) {
        $package = json_decode(file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
        foreach ($package['autoload']['files'] ?? [] as $file) {
            require_once dirname($manifest).'/'.$file;
        }
    }

    // Composer omits the development namespaces of path dependencies.
    $tests = new Composer\Autoload\ClassLoader();
    foreach (glob($root.'/modules/*/*/composer.json') ?: [] as $manifest) {
        $base = dirname($manifest);
        if (!is_dir($base.'/tests')) {
            continue;
        }
        $package = json_decode(file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
        $source = $package['autoload']['psr-4'] ?? [];
        $namespaces = $package['autoload-dev']['psr-4'] ?? [];
        if ($namespaces === []) {
            $prefix = array_key_first($source);
            if ($prefix !== null) {
                $namespaces[$prefix.'Tests\\'] = ['tests/', 'tests/Unit/'];
            }
        }
        foreach ($namespaces + $source as $prefix => $paths) {
            foreach ((array) $paths as $path) {
                $tests->addPsr4($prefix, $base.'/'.$path);
            }
        }
    }
    $tests->register();
})();

$run = getenv('FLEXCRM_TEST_RUN_ID');
if ($run === false) {
    $run = bin2hex(random_bytes(4));
}
if (preg_match('/\A[0-9a-f]{8}\z/', $run) !== 1) {
    throw new RuntimeException('Invalid unit test run ID.');
}

foreach ([
    'APP_ENV' => 'testing',
    'CHASSIS_UNIT_TEST' => '1',
    'DB_CONNECTION' => 'pgsql',
    'DB_HOST' => '127.0.0.1',
    'DB_PORT' => '1',
    'DB_USERNAME' => 'unit_sinkhole',
    'DB_URL' => '',
    'REDIS_HOST' => '127.0.0.1',
    'REDIS_PORT' => '1',
    'REDIS_URL' => '',
    'FLEXCRM_TEST_RUN_ID' => $run,
] as $name => $value) {
    putenv($name.'='.$value);
    $_ENV[$name] = $_SERVER[$name] = $value;
}
