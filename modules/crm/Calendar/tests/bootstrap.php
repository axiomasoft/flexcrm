<?php

declare(strict_types=1);

$root = dirname(__DIR__, 4);
require_once $root.'/packages/testing/tests/bootstrap.php';
spl_autoload_register(static function (string $class) use ($root): void {
    foreach (['AccessControl', 'Calendar', 'Crm', 'Tasks'] as $module) {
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
