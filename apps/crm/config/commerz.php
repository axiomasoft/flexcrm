<?php

declare(strict_types=1);

use FlexCrm\Modules\Sales\Domain\Deal\SyncedQuote;

return [
    'schema_scope' => 'tenant',
    'schema' => 'commerce',
    'stock_mode' => 'inventory',
    'math' => 'brick',
    'connection' => 'tenant',
    'crm_quote_snapshot' => SyncedQuote::class,
];
