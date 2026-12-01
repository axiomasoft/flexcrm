<?php

declare(strict_types=1);

$root = dirname(__DIR__, 5);
require_once $root.'/packages/testing/tests/bootstrap.php';

spl_autoload_register(static function (string $class) use ($root): void {
    foreach (['AccessControl', 'Crm', 'OrgStructure', 'Tasks'] as $module) {
        $prefix = 'FlexCrm\\Modules\\'.$module.'\\';
        if (str_starts_with($class, $prefix)) {
            $path = $root.'/modules/crm/'.$module.'/src/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($path)) {
                require_once $path;
            }

            return;
        }
    }
});
