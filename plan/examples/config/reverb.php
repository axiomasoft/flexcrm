<?php

declare(strict_types=1);

/**
 * Canonical Laravel Reverb (`:8081`) configuration — deployed EXCLUSIVELY inside `apps/comms-social/config/reverb.php`
 * (container `reverb` / `comms-social-realtime`).
 *
 * Security, Scaling & Runtime Invariants (`ADR-047`, `ADR-051`, `S05.4`, `L1-23`, `L3-12`):
 * 1. Secret Isolation: `REVERB_APP_SECRET` is mounted strictly inside `apps/comms-social`
 *    (`/run/secrets/comms-social/reverb_app_secret:ro`) — NEVER distributed to `control-plane`,
 *    `crm-core`, `office-files`, or `ai-gateway`. Cross-cell realtime pushes flow via Outbox / Wire RPC
 *    into `apps/comms-social` pre-ACK intent tables (`UNIQUE(source_event_id, recipient_id)`, `submitting -> uncertain`).
 * 2. High-FD Event Loop (`minfds >= 65536`): Requires PHP `ext-uv` (eliminating ReactPHP `stream_select`'s
 *    1,024 FD cap), container `ulimit nofile: 65536`, Supervisor `minfds=65536`, and Supervisor `autorestart`
 *    covering PHP 8.6 hard OOM exit code `134`.
 * 3. Dedicated Redis 7 Scaling: `REVERB_SCALING_ENABLED=true` over a dedicated Redis 7 connection (`AOF everysec`,
 *    `noeviction`). In TLS production, set `'scheme' => 'tls'` WITHOUT a `tls://` prefix on `host` (prevents silent
 *    `RedisPubSubProvider` subscription failures).
 * 4. Dual Broadcast Auth Endpoints & Mandatory `pusher:signin` Binding (`L1-23`):
 *    - `apps/comms-social` registers BOTH Laravel Broadcast endpoints under authenticated tenant middleware:
 *      (a) **User Auth (`POST /broadcasting/user-auth`, aliased at `/api/v1/realtime/user-auth`):**
 *          Handles `pusher:signin` via Laravel `Broadcast::userRoutes()` (dispatching to
 *          `BroadcastController::authenticateUser()`).
 *          Derives the immutable server-side user key **`{account_hex}:{actor_id}:{session_id}`** strictly from
 *          the verified session/Ed25519 assertion (NEVER trusting client-supplied user IDs) and returns signed
 *          `user_data` (`id`, `account_hex`, `session_epoch`).
 *      (b) **Channel Auth (`POST /broadcasting/auth`, aliased at `/api/v1/realtime/auth`):**
 *          Authorizes private/presence subscriptions ONLY AFTER verifying that `socket_id` has completed
 *          `pusher:signin` bound to the exact server-derived user key `{account_hex}:{actor_id}:{session_id}`
 *          (fail-closed `403 realtime_user_signin_required` if a client attempts to subscribe without signing in!)
 *          AND verifying live `ChannelPolicy` + current `acl_version`.
 *    - Mandatory Tenant-Prefixed Channel Taxonomy (enforced by `FlexCrmChannelNamer`):
 *      - `private-chatom.tenant.{account_hex}.{space}.{id}.v{acl_version}`
 *      - `presence-chatom.tenant.{account_hex}.{space}.{id}.v{acl_version}` (`msg`/`ent` ONLY; forbidden on `omni`)
 *      - `private-acc.{account_hex}.user.{actor_id}` (unified actor control, `disposition='clear'`, `ntf.*`)
 *      - `private-acc.{account_hex}.{company|dept|group}.{scope_id}` / `presence-acc.{account_hex}.company.{company_id}`
 *      - `private-acc.{account_hex}.ai.session.{session_id}` (AI live run stream; carries masked tokens only per `L3-05`)
 *      - `private-acc.{account_hex}.webchat.{session_id}` (isolated external visitors; 0 internal channel auth)
 * 5. `UsersTerminateController` Forced Disconnect & Late-Intent ACL Fence (`<= 5s` 0-byte SLO, `L1-23`, `L3-12`):
 *    - Because every protected subscription requires prior server-verified `pusher:signin` bound to
 *      `{account_hex}:{actor_id}:{session_id}`, invoking Reverb's server-side `UsersTerminateController`
 *      (`POST /apps/{appId}/users/{reverbUserKey}/terminate_connections`, signed with `REVERB_APP_SECRET`)
 *      on `access.active_role.switched`, `access.assignment.revoked`, `identity.membership.revoked`, or
 *      `org.user.deactivated` guarantees immediate socket teardown even for clients ignoring `disposition='clear'`.
 *    - Pending/uncertain realtime publish intents re-check current channel `acl_version` immediately before
 *      dispatch (or carry fetch-on-delivery notification IDs authorized at read time) and abort stale `vN`
 *      intents as `expired_stale` so late payloads never leak onto rotated channels (`L3-12`).
 * 6. Trigger-Gated Seam: Centrifugo `>= 6.9` is NOT deployed at MVP and activates solely behind
 *    `RealtimePublisherPort` if raw non-WS HTTP SSE exceeds `> 200` concurrent clients.
 */
return [
    'default' => env('REVERB_SERVER', 'reverb'),

    'servers' => [
        'reverb' => [
            'host' => env('REVERB_SERVER_HOST', '0.0.0.0'),
            'port' => (int) env('REVERB_SERVER_PORT', 8081),
            'path' => env('REVERB_SERVER_PATH', ''),
            'hostname' => env('REVERB_HOST', 'reverb.comms-social.internal'),
            'options' => [
                'tls' => [],
            ],
            'max_request_size' => (int) env('REVERB_MAX_REQUEST_SIZE', 10000),
            'scaling' => [
                'enabled' => (bool) env('REVERB_SCALING_ENABLED', true),
                'channel' => env('REVERB_SCALING_CHANNEL', 'flexcrm:reverb:scale'),
                'server' => [
                    'url' => env('REVERB_REDIS_URL'),
                    'host' => env('REVERB_REDIS_HOST', env('REDIS_HOST', 'redis')),
                    'port' => (string) env('REVERB_REDIS_PORT', (string) env('REDIS_PORT', '6379')),
                    'username' => env('REVERB_REDIS_USERNAME'),
                    'password' => env('REVERB_REDIS_PASSWORD', env('REDIS_PASSWORD')),
                    // Dedicated Redis 7 DB isolated from `tenant`, `central`, and `flexcrm_session`.
                    'database' => env('REVERB_REDIS_DB', '4'),
                    // Explicit scheme ('tcp' | 'tls') — NEVER prepend `tls://` onto `host`!
                    'scheme' => env('REVERB_REDIS_SCHEME', 'tcp'),
                    'timeout' => (int) env('REVERB_REDIS_TIMEOUT', 60),
                ],
            ],
            'pulse_ingest_interval' => 15,
            'telescope_ingest_interval' => 15,
        ],
    ],

    'apps' => [
        'provider' => 'config',

        'apps' => [
            [
                'key' => env('REVERB_APP_KEY'),
                // Mounted strictly in `comms-social-realtime` (`/run/secrets/comms-social/reverb_app_secret:ro`).
                'secret' => env('REVERB_APP_SECRET'),
                'app_id' => env('REVERB_APP_ID', 'flexcrm-comms-social'),
                'options' => [
                    'host' => env('REVERB_HOST', 'reverb.comms-social.internal'),
                    'port' => (int) env('REVERB_PORT', 8081),
                    'scheme' => env('REVERB_SCHEME', 'http'),
                    'useTLS' => env('REVERB_SCHEME', 'http') === 'https',
                ],
                // Explicit trusted origin allowlist (never '*' in production).
                'allowed_origins' => array_values(array_filter(array_map(
                    'trim',
                    explode(',', (string) env('REVERB_ALLOWED_ORIGINS', 'https://app.flex1.ru')),
                ))),
                'ping_interval' => (int) env('REVERB_APP_PING_INTERVAL', 30),
                'activity_timeout' => (int) env('REVERB_APP_ACTIVITY_TIMEOUT', 60),
                // Sized alongside OS `ulimit -n >= 65536`, Supervisor `minfds >= 65536`, and `ext-uv`.
                'max_connections' => (int) env('REVERB_APP_MAX_CONNECTIONS', 25000),
                'max_message_size' => (int) env('REVERB_APP_MAX_MESSAGE_SIZE', 10000),
            ],
        ],
    ],
];

/*
|--------------------------------------------------------------------------
| Companion Broadcast Auth Wiring (`apps/comms-social/routes/channels.php` &
| `CommsRealtimeServiceProvider::boot()`, `L1-23`)
|--------------------------------------------------------------------------
| 1. Register BOTH Laravel broadcasting endpoints with authenticated tenant
|    context middleware (zero closures in `config/*.php`):
|      - `POST /broadcasting/user-auth` (alias `POST /api/v1/realtime/user-auth`):
|        Executes `pusher:signin`, computing server-derived user key
|        `sprintf('%s:%s:%s', $ctx->accountHex, $ctx->actorId, $ctx->sessionId)`
|        and binding `socket_id -> reverbUserKey` in Redis (`EX 3600`).
|      - `POST /broadcasting/auth` (alias `POST /api/v1/realtime/auth`):
|        Verifies `socket_id` completed `pusher:signin` for the exact
|        server-derived `reverbUserKey` BEFORE evaluating channel ACL or
|        issuing a private/presence channel signature; rejects unsigned-in
|        sockets fail-closed with `403 realtime_user_signin_required`.
| 2. Revocation & Forced Teardown (`UsersTerminateController`):
|      - `POST /apps/{appId}/users/{reverbUserKey}/terminate_connections`
|        terminates every socket bound to the revoked user key (`<= 5s` SLO,
|        0 bytes leaked to modified clients ignoring `disposition='clear'`).
*/
