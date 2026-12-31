<?php

declare(strict_types=1);

// Product-owned tenant migration wrapper delegating to flexcms/outbox schema installer (S21).
return require dirname(__DIR__, 3).'/apps/feed/vendor/flexcms/outbox/database/migrations/integration_schema_installer.php';
