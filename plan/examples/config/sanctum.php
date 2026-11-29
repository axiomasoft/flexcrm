<?php

declare(strict_types=1);

/**
 * Canonical Laravel Sanctum (`4.x`) configuration for FlexCRM (`Laravel ^13.44`, PHP `^8.6`),
 * deployed in `apps/control-plane/config/sanctum.php` (Global Identity IdP, `Н1–Н4`, `D40`).
 *
 * Dual-Mode Production API Auth Architecture (`S03 §3.1`, `Slice 01`, `Slice 02`):
 * 1. Stateful SPA Browser Sessions (`EnsureFrontendRequestsAreStateful`):
 *    - Browser SPAs authenticate via `GET /sanctum/csrf-cookie` + `POST /api/v1/auth/login`
 *      (headless `Laravel Fortify`), receiving an `HttpOnly; Secure; SameSite=Lax` session cookie
 *      backed by the explicitly named Redis 7 cache store `session.store = 'flexcrm_session'`
 *      (`DB 2`, prefix `sess:`, `AOF everysec`, `noeviction`).
 *    - Personal Access Tokens / Bearer tokens are STRICTLY FORBIDDEN in browser `localStorage` or
 *      `sessionStorage` (prevents XSS token exfiltration).
 *    - Cross-site POST callbacks (PSP 3DS/checkout returns, SAML ACS endpoints) mount dedicated
 *      stateless/callback routes issuing explicit `SameSite=None; Secure` cookies ONLY where required
 *      (PHP 8.6 strict cookie attribute handling) — NEVER downgrading the primary session cookie.
 * 2. Scoped Sanctum Personal Access Tokens / API Keys (Server-to-Server & External MCP):
 *    - Issued via `POST /api/v1/auth/tokens` with secret-scanner prefix `flx_pat_` and bounded TTL
 *      (NEVER unbounded in production).
 *    - `sanctum.expiration` is set to the 90-day global policy ceiling (`129600` minutes) because
 *      `Laravel\Sanctum\Guard` enforces BOTH global token age AND per-token `expires_at` (`L1-20`).
 *      When a caller omits an explicit TTL at issuance, `CreateApiTokenAction` applies the 24-hour
 *      default (`flexcrm_api_keys.default_ttl_minutes = 1440`), while explicitly requested lifetimes
 *      (e.g., 7d up to `max_ttl_days = 90`) remain valid past 24h until their own `expires_at`.
 *    - Custom `FlexCrmPersonalAccessToken` binds `principal_type = 'api_key'` plus immutable
 *      `(account_id, company_id, active_role_id)` and explicit `abilities[]` (intersected with
 *      `Tariffler ∩ AzGuard` at Tx0). Calling `POST /api/v1/auth/switch-role` with an API key
 *      always fails closed with `403 role_switch_forbidden_for_api_key`.
 * 3. `config:cache` Safety:
 *    - Strictly scalar/array/`env()` expressions — ZERO PHP closures so `php artisan config:cache`
 *      succeeds deterministically in all 5 macro-cells.
 *
 * -----------------------------------------------------------------------------------------------
 * Companion `config/cors.php` (explicit credentialed allowlist — NEVER `*` with credentials):
 *   'paths' => ['api/v1/*', 'sanctum/csrf-cookie', 'broadcasting/auth', 'broadcasting/user-auth', 'mcp/v1', 'mcp/v1/*'],
 *   'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
 *   'allowed_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('CORS_ALLOWED_ORIGINS', 'https://app.flex1.ru'))))),
 *   'allowed_origins_patterns' => [],
 *   'allowed_headers' => [
 *       'Accept', 'Authorization', 'Content-Type', 'Idempotency-Key', 'If-Match',
 *       'X-XSRF-TOKEN', 'X-Requested-With', 'X-Company-Id', 'X-Active-Role-Id',
 *       'traceparent', 'tracestate', 'Mcp-Method', 'Mcp-Name', 'MCP-Protocol-Version',
 *   ],
 *   'exposed_headers' => [
 *       'ETag', 'Retry-After', 'X-FlexCrm-Idempotency-Replayed',
 *       'X-RateLimit-Limit', 'X-RateLimit-Remaining', 'X-RateLimit-Reset', 'traceparent',
 *   ],
 *   'max_age' => 600,
 *   'supports_credentials' => true,
 *
 * Companion `config/fortify.php` (Headless API-only Auth — ZERO `/register` per `D40` / `Н4`):
 *   'guard' => 'web',
 *   'passwords' => 'identities',
 *   'username' => 'email',
 *   'prefix' => 'api/v1/auth',
 *   'views' => false, // Strictly headless JSON API; Blade views and named `password.reset` view route disabled
 *   'spa_reset_password_url' => env('FORTIFY_SPA_RESET_PASSWORD_URL', 'https://app.flex1.ru/auth/reset-password'),
 *   'features' => [
 *       Laravel\Fortify\Features::resetPasswords(),
 *       Laravel\Fortify\Features::updatePasswords(),
 *       Laravel\Fortify\Features::twoFactorAuthentication(['confirm' => true, 'confirmPassword' => true]),
 *       // FORBIDDEN (`D40`/`Н4`): Laravel\Fortify\Features::registration() MUST NEVER be enabled!
 *   ],
 *   // Trusted SPA Reset Link (`L1-22`): `ControlPlaneAuthServiceProvider::boot()` MUST register:
 *   //   \Illuminate\Auth\Notifications\ResetPassword::createUrlUsing(
 *   //       static fn (object $notifiable, string $token): string =>
 *   //           rtrim((string) config('fortify.spa_reset_password_url'), '/')
 *   //           . '?token=' . rawurlencode($token)
 *   //           . '&email=' . rawurlencode((string) $notifiable->getEmailForPasswordReset())
 *   //   );
 *   // This avoids Laravel's default `route('password.reset')` lookup (absent when `views => false`).
 *   // `POST /api/v1/auth/reset-password` is strictly the API token redemption endpoint.
 *   // Anti-enumeration: `POST /api/v1/auth/forgot-password` ALWAYS returns `200 OK` with constant
 *   // response body regardless of whether the email exists in `identity.cp_identities`.
 *
 * Companion `config/session.php` + `config/cache.php` + `config/database.php` (`L1-21`, `tenant.facilities.session = false`):
 *   // `config/session.php` MUST explicitly set BOTH `store` AND `connection` (`SessionManager` resolves
 *   // `session.store` separately from `session.connection` and otherwise falls back to the default `redis` store):
 *   'driver' => 'redis',
 *   'store' => env('SESSION_STORE', 'flexcrm_session'),           // Named cache store in `config/cache.php`
 *   'connection' => env('SESSION_CONNECTION', 'flexcrm_session'), // Named Redis connection in `config/database.php`
 *   'cookie' => env('SESSION_COOKIE', 'flexcrm_session'),
 *   'http_only' => true,
 *   'secure' => true,
 *   'same_site' => 'lax',              // Explicit `SameSite=None; Secure` ONLY on cross-site POST PSP/SAML callbacks
 *   'partitioned' => false,
 *
 *   // `config/cache.php` (`stores.flexcrm_session` — prefix set on ONE layer ONLY!):
 *   'flexcrm_session' => [
 *       'driver' => 'redis',
 *       'connection' => 'flexcrm_session',
 *       'lock_connection' => 'flexcrm_session',
 *       'prefix' => 'sess:',           // Sole prefix layer; `cache:clear` on tenant/central never evicts sessions
 *   ],
 *
 *   // `config/database.php` (`redis.flexcrm_session` — Redis 7 DB 2, `AOF everysec`, `noeviction`):
 *   'flexcrm_session' => [
 *       'host' => env('SESSION_REDIS_HOST', env('REDIS_HOST', 'redis')),
 *       'password' => env('SESSION_REDIS_PASSWORD', env('REDIS_PASSWORD')),
 *       'port' => (int) env('SESSION_REDIS_PORT', (int) env('REDIS_PORT', 6379)),
 *       'database' => (int) env('SESSION_REDIS_DB', 2),
 *       'options' => [
 *           'prefix' => '',            // Empty on Redis connection layer so raw Redis DB 2 keys are `sess:<id>`, NEVER `sess:sess:<id>`!
 *       ],
 *   ],
 *
 * Companion Named Laravel `RateLimiter` Buckets (`AppServiceProvider::boot()`, RFC 9457 `429` + `Retry-After`):
 *   - `auth-login`: 5/min per `strtolower(email)|ip` + 20/min per IP (protects login, 2FA, forgot-password)
 *   - `api-read`:   300/min per `{account_id}:{actor_id}` (GET/HEAD endpoints, plan-tiered ceiling)
 *   - `api-write`:  120/min per `{account_id}:{actor_id}` (mutating POST/PUT/PATCH/DELETE + imports/exports)
 *   - `webhook-in`: 600/min per `{provider}:{binding_key}` (inbound `/webhooks/omni/*`, PSP, Vaulter hooks)
 *   - `mcp-call`:   60/min per `{account_id}:{actor_id}:{active_role_id}` (paired with ControLLM token/credit clamps)
 * -----------------------------------------------------------------------------------------------
 */
return [
    /*
    |--------------------------------------------------------------------------
    | Stateful Domains (SPA Cookie Session Authentication)
    |--------------------------------------------------------------------------
    | First-party web origins permitted to use Sanctum stateful cookies + CSRF
    | (`EnsureFrontendRequestsAreStateful`). Wildcards are forbidden in prod.
    */
    'stateful' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env(
            'SANCTUM_STATEFUL_DOMAINS',
            'app.flex1.ru,admin.flex1.ru,localhost:3000,127.0.0.1:3000',
        )),
    ))),

    /*
    |--------------------------------------------------------------------------
    | Sanctum Guards
    |--------------------------------------------------------------------------
    | Checked in order for incoming stateful SPA requests before falling back
    | to scoped Personal Access Tokens (`flx_pat_*`).
    */
    'guard' => ['web'],

    /*
    |--------------------------------------------------------------------------
    | Personal Access Token Global Expiration Ceiling (Minutes) — `L1-20`
    |--------------------------------------------------------------------------
    | Global policy ceiling = 90 days (`129600` minutes). Sanctum's `Guard`
    | requires BOTH global `expiration` AND per-token `expires_at` to pass.
    | The 24-hour (`1440` min) default TTL is applied at token issuance when
    | the caller omits `expires_at`; explicit lifetimes up to 90d survive >24h
    | until their own `expires_at`. Unbounded (`null`) is banned in production.
    */
    'expiration' => (int) env('SANCTUM_TOKEN_EXPIRATION_MINUTES', 129600),

    /*
    |--------------------------------------------------------------------------
    | Token Prefix (Secret Scanning & Static Leak Detection)
    |--------------------------------------------------------------------------
    | Prefixes every minted Sanctum PAT/API key so CI/git secret scanners detect
    | accidental commits immediately. Never stored in browser `localStorage`.
    */
    'token_prefix' => env('SANCTUM_TOKEN_PREFIX', 'flx_pat_'),

    /*
    |--------------------------------------------------------------------------
    | Sanctum Stateful Request Middleware (`Laravel ^13.44` / `Sanctum 4.x`)
    |--------------------------------------------------------------------------
    */
    'middleware' => [
        'authenticate_session' => Laravel\Sanctum\Http\Middleware\AuthenticateSession::class,
        'encrypt_cookies' => Illuminate\Cookie\Middleware\EncryptCookies::class,
        'validate_csrf_token' => Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | FlexCRM Scoped API Key, Session & Headless Reset Policy
    |--------------------------------------------------------------------------
    | Read by `ControlPlaneAuthServiceProvider` when minting/validating PATs
    | and configuring `ResetPassword::createUrlUsing()`. Zero closures here.
    */
    'flexcrm_api_keys' => [
        'principal_type' => 'api_key',
        'require_pinned_account_and_role' => true,
        'forbid_role_switch' => true, // `POST /api/v1/auth/switch-role` -> `403 role_switch_forbidden_for_api_key`
        'default_ttl_minutes' => (int) env('SANCTUM_API_KEY_DEFAULT_TTL_MINUTES', 1440), // Applied at issuance when TTL omitted
        'max_ttl_days' => (int) env('SANCTUM_API_KEY_MAX_TTL_DAYS', 90),                 // Matches `expiration = 129600`
        'forbid_browser_storage_header_hint' => true,
    ],

    'flexcrm_session' => [
        'store' => env('SESSION_STORE', 'flexcrm_session'),
        'redis_db' => (int) env('SESSION_REDIS_DB', 2),
        // Applied strictly on `cache.stores.flexcrm_session.prefix`; `database.redis.flexcrm_session.options.prefix` MUST be `''`.
        'prefix' => 'sess:',
        'redis_connection_prefix' => '',
    ],

    'flexcrm_password_reset' => [
        'spa_reset_url' => env('FORTIFY_SPA_RESET_PASSWORD_URL', 'https://app.flex1.ru/auth/reset-password'),
        'register_via' => 'Illuminate\\Auth\\Notifications\\ResetPassword::createUrlUsing',
    ],
];
