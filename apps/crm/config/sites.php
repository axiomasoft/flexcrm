<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Trusted Public Site Domain Claims
    |--------------------------------------------------------------------------
    |
    | Maps normalized public hostnames to a single verified tenant binding,
    | company, site, and domain claim identifier. Unknown hosts or mismatched
    | bindings are rejected before any tenant SQL is executed.
    |
    */
    'trusted_domains' => [],

    /*
    |--------------------------------------------------------------------------
    | Public Release Media Settings
    |--------------------------------------------------------------------------
    |
    | Base URL for opaque public media copies issued via Files Wire grants.
    | Raw private Files/Vaulter URLs must never appear in rendered public HTML.
    |
    */
    'public_media_base_url' => env('FLEXCRM_SITES_PUBLIC_MEDIA_BASE_URL', '/public-media'),

    /*
    |--------------------------------------------------------------------------
    | Release Limits
    |--------------------------------------------------------------------------
    */
    'max_pages_per_release' => 200,
    'cache_max_age_seconds' => 300,
];
