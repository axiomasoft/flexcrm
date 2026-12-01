<?php

declare(strict_types=1);

require_once __DIR__.'/../Unit/bootstrap.php';

$root = dirname(__DIR__, 5);
require_once $root.'/packages/testing/tests/integration-bootstrap.php';
require_once $root.'/modules/files/DocumentVault/tests/Unit/FilesTestScope.php';
require_once $root.'/modules/files/DocumentVault/tests/Integration/DocumentAclAndHold/VaultAclDatabaseTestCase.php';
