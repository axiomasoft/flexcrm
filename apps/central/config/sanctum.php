<?php

declare(strict_types=1);

return [
    'stateful' => array_values(array_filter(
        array_map('trim', explode(',', (string) env('SANCTUM_STATEFUL_DOMAINS', 'app.flex1.ru,admin.flex1.ru'))),
        static fn (string $value): bool => preg_match('/\A(?:\*\.)?[a-zA-Z0-9.-]+(?::[0-9]{1,5})?\z/', $value) === 1,
    )),
    'guard' => ['web'],
    'routes' => false,
    'last_used_at' => false,
    'expiration' => 129600,
    'token_prefix' => 'flx_pat_',
    'middleware' => [
        'authenticate_session' => Laravel\Sanctum\Http\Middleware\AuthenticateSession::class,
        'encrypt_cookies' => Illuminate\Cookie\Middleware\EncryptCookies::class,
        'validate_csrf_token' => FlexCrm\Modules\Identity\Presentation\SpaCsrfToken::class,
    ],
];
