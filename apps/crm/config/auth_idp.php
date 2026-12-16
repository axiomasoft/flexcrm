<?php

declare(strict_types=1);

return [
    'issuer' => env('AUTH_IDP_ISSUER', 'https://id.flex1.ru'),
    'verification_key_directory' => env('CRM_IDP_VERIFICATION_KEYS_DIR', '/run/secrets/crm/idp-ed25519'),
];
