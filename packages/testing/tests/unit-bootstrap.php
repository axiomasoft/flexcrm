<?php

declare(strict_types=1);

require __DIR__.'/bootstrap.php';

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
