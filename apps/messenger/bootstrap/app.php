<?php

declare(strict_types=1);

use FlexChassis\Runtime\Service;
use FlexChassis\Testing\LaravelDestructiveGuard;
use FlexChassis\Testing\TestEnvironment;
use FlexChassis\Testing\TestGuardConfig;

if (!class_exists(Service::class) || !class_exists(TestGuardConfig::class)) {
    require_once dirname(__DIR__, 3).'/packages/runtime/src/bootstrap.php';
}

$app = Service::configure(dirname(__DIR__), 'messenger')->create();
$app->afterBootstrapping(\Illuminate\Foundation\Bootstrap\LoadConfiguration::class, static function ($app): void {
    // Keep existing Chatom and Messenger Redis state across the process split.
    $app->make('config')->set('database.redis.options.prefix', 'comms_');
});
$config = TestGuardConfig::forPrefix('flexcrm');
$guard = new LaravelDestructiveGuard($config);
$app->instance(TestGuardConfig::class, $config);
$app->instance(LaravelDestructiveGuard::class, $guard);
TestEnvironment::configure($app, $config);
$guard->register($app);

return $app;
