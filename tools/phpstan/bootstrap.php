<?php

declare(strict_types=1);

namespace Larastan\Larastan {
    if (! defined(__NAMESPACE__.'\\LARAVEL_VERSION')) {
        define(__NAMESPACE__.'\\LARAVEL_VERSION', '13.45.0');
    }
}

namespace {
    if (! defined('LARAVEL_VERSION')) {
        define('LARAVEL_VERSION', '13.45.0');
    }
    if (! function_exists('app')) {
        /**
         * @param  array<string, mixed>  $parameters
         */
        function app(?string $abstract = null, array $parameters = []): mixed
        {
            $container = \Illuminate\Container\Container::getInstance();

            return $abstract === null ? $container : $container->make($abstract, $parameters);
        }
    }
    if (! function_exists('app_path')) {
        function app_path(string $path = ''): string
        {
            return $path;
        }
    }
    if (! function_exists('base_path')) {
        function base_path(string $path = ''): string
        {
            return $path;
        }
    }
    if (! function_exists('config_path')) {
        function config_path(string $path = ''): string
        {
            return $path;
        }
    }
    if (! function_exists('database_path')) {
        function database_path(string $path = ''): string
        {
            return $path;
        }
    }
    if (! function_exists('resource_path')) {
        function resource_path(string $path = ''): string
        {
            return $path;
        }
    }
    if (! function_exists('storage_path')) {
        function storage_path(string $path = ''): string
        {
            return $path;
        }
    }
    if (! function_exists('now')) {
        function now(): \Carbon\CarbonImmutable
        {
            return \Carbon\CarbonImmutable::now();
        }
    }
    if (! function_exists('config')) {
        function config(array|string|null $key = null, mixed $default = null): mixed
        {
            return $default;
        }
    }

    (static function (): void {
        $root = dirname(__DIR__, 2);
        $testAutoload = getenv('TEST_FRAMEWORK_AUTOLOAD');
        if (is_string($testAutoload) && $testAutoload !== '' && is_file($testAutoload)) {
            require_once $testAutoload;
        }
        $psr4 = [];
        $classmap = [];
        $skipPrefix = static fn (string $name): bool => str_starts_with($name, 'PHPUnit\\')
            || str_starts_with($name, 'SebastianBergmann\\')
            || str_starts_with($name, 'PHPStan\\');

        foreach (glob($root.'/apps/*/vendor/composer') ?: [] as $composerDir) {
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

        if (!class_exists(\Illuminate\Container\Container::class)) {
            return;
        }

        $existing = \Illuminate\Container\Container::getInstance();
        if (
            class_exists(\Illuminate\Foundation\Application::class)
            && $existing instanceof \Illuminate\Foundation\Application
            && $existing->hasBeenBootstrapped()
        ) {
            return;
        }

        if (class_exists(\Illuminate\Foundation\Application::class)) {
            $app = new \Illuminate\Foundation\Application($root);
            $app->instance(\Illuminate\Foundation\Application::class, $app);
        } else {
            $app = new \Illuminate\Container\Container();
        }
        \Illuminate\Container\Container::setInstance($app);
        $app->instance(\Illuminate\Contracts\Container\Container::class, $app);
        if (class_exists(\Illuminate\Events\Dispatcher::class)) {
            $app->instance(
                \Illuminate\Contracts\Events\Dispatcher::class,
                new \Illuminate\Events\Dispatcher($app),
            );
        }
        if (class_exists(\Illuminate\Config\Repository::class)) {
            $app->instance(
                'config',
                new \Illuminate\Config\Repository([]),
            );
        }
    })();
}
