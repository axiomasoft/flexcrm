<?php

declare(strict_types=1);

use FlexCrm\Modules\Provisioning\Presentation\Console\BootstrapRolesCommand;
use FlexCrm\Modules\Provisioning\Presentation\Console\BuildTemplateCommand;
use FlexCrm\Modules\Provisioning\Presentation\Console\RunFleetMigrationCommand;
use Illuminate\Console\Application;

$root = dirname(__DIR__, 3);
spl_autoload_register(static function (string $class) use ($root): void {
    $namespaces = [
        'FlexCrm\\Modules\\Provisioning\\' => '/modules/control-plane/Provisioning/src/',
        'FlexCrm\\DbVerify\\' => '/tools/db-verify/src/',
    ];
    foreach ($namespaces as $prefix => $directory) {
        if (str_starts_with($class, $prefix)) {
            $file = $root.$directory.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) {
                require_once $file;
            }
            return;
        }
    }
});

Application::starting(static fn (Application $artisan) => $artisan->resolveCommands([
    BootstrapRolesCommand::class,
    BuildTemplateCommand::class,
    RunFleetMigrationCommand::class,
]));
