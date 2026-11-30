<?php

declare(strict_types=1);

return [
    'issuer' => env('AUTH_IDP_ISSUER', 'https://id.flex1.ru'),
    'key_directory' => '/run/secrets/central/idp-ed25519',
    'wire_key_directory' => '/run/secrets/central/wire',
    'password_reset_url' => env('FORTIFY_SPA_RESET_PASSWORD_URL', 'https://app.flex1.ru/auth/reset-password'),
    'online_identity_proof' => true,
    'wire_edge_issuer' => 'edge-auth',
];
