<?php

declare(strict_types=1);

return [
    'node_binary' => env('FILES_DOCX_NODE_BINARY', '/usr/local/bin/node'),
    'cli_path' => env('FILES_DOCX_CLI_PATH', dirname(__DIR__, 3).'/.private-vendor/vaulter-editor-pro/packages/docx/dist/cli.js'),
    'scratch_root' => env('FILES_DOCX_SCRATCH_ROOT', env('APP_ENV', 'production') === 'production' ? '/var/lib/flexcrm/storage/tmp' : '/tmp'),
];
