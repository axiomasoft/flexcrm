<?php

declare(strict_types=1);

$root = dirname(__DIR__, 5);
$autoload = getenv('FLEXCRM_CRM_VENDOR_AUTOLOAD') ?: $root.'/apps/crm/vendor/autoload.php';
if (is_file($autoload)) {
    require_once $autoload;
}
require_once $root.'/tools/testing/autoload-platform.php';
spl_autoload_register(static function (string $class) use ($root): void {
    $parts = explode('\\', $class, 4);
    if (count($parts) !== 4 || $parts[0] !== 'FlexCrm' || $parts[1] !== 'Modules'
        || !in_array($parts[2], ['Workflows', 'SmartProcesses', 'Tasks', 'Access', 'Organization'], true)) {
        return;
    }
    $path = $root.'/modules/crm/'.$parts[2].'/src/'.str_replace('\\', '/', $parts[3]).'.php';
    if (is_file($path)) {
        require_once $path;
    }
});
