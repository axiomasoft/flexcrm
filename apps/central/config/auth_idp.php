<?php

declare(strict_types=1);

return [
    'issuer' => env('AUTH_IDP_ISSUER', 'https://id.flex1.ru'),
    'key_directory' => '/run/secrets/central/idp-ed25519',
    'wire_key_directory' => '/run/secrets/central/wire',
    'password_reset_url' => env('FORTIFY_SPA_RESET_PASSWORD_URL', 'https://app.flex1.ru/auth/reset-password'),
    'registration_verify_url' => env('AUTH_IDP_REGISTRATION_VERIFY_URL', 'https://flex1.ru/verify-email'),
    'online_identity_proof' => true,
    'crm_wire_origin' => env('FLEXCRM_CRM_WIRE_ORIGIN', ''),
    'wire_edge_issuer' => 'edge-auth',
];
