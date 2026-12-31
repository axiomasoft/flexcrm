<?php

declare(strict_types=1);

$root = dirname(__DIR__, 5);
require_once $root.'/tools/testing/autoload-platform.php';
spl_autoload_register(static function (string $class) use ($root): void {
    if (str_starts_with($class, 'App\\Tenancy\\')) {
        $file = $root.'/apps/crm/app/Tenancy/'.substr($class, strlen('App\\Tenancy\\')).'.php';
        if (is_file($file)) {
            require_once $file;
        }

        return;
    }
    foreach (['Tasks', 'Projects', 'Access', 'Organization'] as $module) {
        $prefix = 'FlexCrm\\Modules\\'.$module.'\\';
        if (str_starts_with($class, $prefix)) {
            $file = $root.'/modules/crm/'.$module.'/src/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) {
                require_once $file;
            }

            return;
        }
    }
});
