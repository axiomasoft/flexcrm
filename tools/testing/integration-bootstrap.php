<?php

declare(strict_types=1);

require __DIR__.'/bootstrap.php';

if (getenv('CHASSIS_UNIT_TEST') === '1') {
    throw new RuntimeException('Integration tests cannot use the unit-test profile.');
}

$cacheDirectory = sys_get_temp_dir().'/acceptance-boot-'.bin2hex(random_bytes(8));
if (! mkdir($cacheDirectory, 0700)) {
    throw new RuntimeException('Could not isolate acceptance bootstrap manifests.');
}
foreach (['APP_PACKAGES_CACHE' => 'packages.php', 'APP_SERVICES_CACHE' => 'services.php'] as $variable => $file) {
    $value = $cacheDirectory.'/'.$file;
    putenv($variable.'='.$value);
    $_ENV[$variable] = $_SERVER[$variable] = $value;
}
$cacheOwnerPid = getmypid();
register_shutdown_function(static function () use ($cacheDirectory, $cacheOwnerPid): void {
    if (getmypid() !== $cacheOwnerPid) {
        return;
    }

    foreach (glob($cacheDirectory.'/*') ?: [] as $path) {
        unlink($path);
    }
    rmdir($cacheDirectory);
});
