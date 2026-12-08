<?php

declare(strict_types=1);

ini_set('memory_limit', '512M');

require __DIR__.'/bootstrap.php';

(static function (): void {
    $root = dirname(__DIR__, 3);
    $psr4 = [];
    $classmap = [];
    $autoloadFiles = [];
    $skipPrefix = static fn (string $name): bool => str_starts_with($name, 'PHPUnit\\') || str_starts_with($name, 'SebastianBergmann\\');

    foreach (glob($root.'/apps/*/vendor/composer') ?: [] as $composerDir) {
        if (is_file($composerDir.'/autoload_files.php')) {
            /** @var array<string, string> $files */
            $files = require $composerDir.'/autoload_files.php';
            foreach ($files as $id => $file) {
                if (! isset($autoloadFiles[$id]) && is_file($file)) {
                    $autoloadFiles[$id] = $file;
                }
            }
        }
        if (is_file($composerDir.'/autoload_classmap.php')) {
            /** @var array<string, string> $map */
            $map = require $composerDir.'/autoload_classmap.php';
            foreach ($map as $class => $file) {
                if (! $skipPrefix($class) && ! isset($classmap[$class])) {
                    $classmap[$class] = $file;
                }
            }
        }
        if (is_file($composerDir.'/autoload_psr4.php')) {
            /** @var array<string, string|list<string>> $map */
            $map = require $composerDir.'/autoload_psr4.php';
            foreach ($map as $prefix => $dirs) {
                if ($skipPrefix($prefix)) {
                    continue;
                }
                foreach ((array) $dirs as $dir) {
                    $psr4[$prefix][] = rtrim((string) $dir, '/').'/';
                }
            }
        }
    }

    $composerGlobs = array_merge(
        glob($root.'/packages/*/composer.json') ?: [],
        glob($root.'/modules/*/*/composer.json') ?: [],
        glob($root.'/modules/*/composer.json') ?: [],
        glob($root.'/tools/*/composer.json') ?: [],
        glob($root.'/tools/composer.json') ?: [],
    );
    foreach ($composerGlobs as $cf) {
        $data = json_decode((string) file_get_contents($cf), true);
        if (! is_array($data)) {
            continue;
        }
        $baseDir = dirname($cf);
        foreach (['autoload', 'autoload-dev'] as $section) {
            foreach ($data[$section]['files'] ?? [] as $relativePath) {
                // Use Composer's identifier so a later cell loader can share this eager file.
                $id = md5($data['name'].':'.$relativePath);
                $autoloadFiles[$id] ??= $baseDir.'/'.$relativePath;
            }
            foreach ($data[$section]['psr-4'] ?? [] as $prefix => $paths) {
                if ($skipPrefix((string) $prefix)) {
                    continue;
                }
                foreach ((array) $paths as $rel) {
                    $psr4[$prefix][] = rtrim($baseDir.'/'.trim((string) $rel, '/'), '/').'/';
                }
            }
        }
        if (str_starts_with($cf, $root.'/modules/') && empty($data['autoload-dev']['psr-4']) && is_dir($baseDir.'/tests')) {
            $firstPrefix = array_key_first($data['autoload']['psr-4'] ?? []);
            if (is_string($firstPrefix) && $firstPrefix !== '') {
                $psr4[rtrim($firstPrefix, '\\').'\\Tests\\'][] = $baseDir.'/tests/';
                $psr4[rtrim($firstPrefix, '\\').'\\Tests\\'][] = $baseDir.'/tests/Unit/';
            }
        }
    }

    spl_autoload_register(static function (string $class) use ($psr4, $classmap): void {
        if (isset($classmap[$class]) && is_file($classmap[$class])) {
            require_once $classmap[$class];
            return;
        }
        foreach ($psr4 as $prefix => $dirs) {
            if (str_starts_with($class, $prefix)) {
                $rel = str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
                foreach ($dirs as $dir) {
                    if (is_file($dir.$rel)) {
                        require_once $dir.$rel;
                        return;
                    }
                }
            }
        }
    }, true, false);

    foreach ($autoloadFiles as $id => $file) {
        if (empty($GLOBALS['__composer_autoload_files'][$id])) {
            $GLOBALS['__composer_autoload_files'][$id] = true;
            require $file;
        }
    }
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
