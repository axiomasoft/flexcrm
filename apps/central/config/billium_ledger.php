<?php

declare(strict_types=1);

return [
    'origin' => env('BILLIUM_LEDGER_ORIGIN'),
    'tenant' => env('BILLIUM_LEDGER_TENANT'),
    'installation_ref' => env('BILLIUM_LEDGER_INSTALLATION_REF'),
    'seller_ref' => env('BILLIUM_LEDGER_SELLER_REF'),
    'accounts_file' => env('BILLIUM_LEDGER_ACCOUNTS_FILE'),
    'client_kid' => env('BILLIUM_LEDGER_CLIENT_KID'),
    'client_seed_file' => env('BILLIUM_LEDGER_CLIENT_SEED_FILE'),
    'server_kid' => env('BILLIUM_LEDGER_SERVER_KID'),
    'server_key_hex' => env('BILLIUM_LEDGER_SERVER_KEY_HEX'),
    'ca_pem' => env('BILLIUM_LEDGER_CA_FILE'),
    'client_cert_pem' => env('BILLIUM_LEDGER_CLIENT_CERT_FILE'),
    'client_key_pem' => env('BILLIUM_LEDGER_CLIENT_KEY_FILE'),
];
