<?php

declare(strict_types=1);

require_once __DIR__.'/../Unit/bootstrap.php';
require_once dirname(__DIR__, 5).'/packages/testing/tests/integration-bootstrap.php';

if (getenv('FLEXCRM_TEST_RUN_ID') === false) {
    putenv('FLEXCRM_TEST_RUN_ID='.bin2hex(random_bytes(4)));
}
