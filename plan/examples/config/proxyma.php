<?php

declare(strict_types=1);

use Proxyma\Domain\Policy\TenantKey;

/**
 * Canonical `axiomasoft/proxyma-core` (`0.1.0`) configuration for `apps/ai-gateway/config/proxyma.php`.
 *
 * STRICTLY CLOSED ALLOWLIST (`Proxyma\Configuration\ProxymaOptions::TOP_KEYS` — 16 base keys + `PR-PX1` `schema`):
 *   ['connection', 'table_prefix', 'default_tenant', 'settings', 'safety', 'transactions', 'queue',
 *    'wire', 'traffic_shares', 'health', 'health_cooldown_scopes', 'scheduler', 'maintenance',
 *    'tls', 'extensions', 'policy'] + upstream `PR-PX1` (`P0.8`) `'schema' => 'ai_pxm'`.
 *   Sub-sections (`safety`, `transactions`, `queue`, `health`, `maintenance`, `tls`, `extensions`, `policy`)
 *   all enforce `rejectUnknownKeys()` via their respective `*Options::fromArray()` factories!
 *
 * Hard Architectural & Security Invariants (`ADR-060`, `P0.8` `PR-PX1`):
 * 1. HARD PROHIBITION — NEVER FOR LLM SSE STREAMING:
 *    - `Proxyma`'s `PhysicalHttpTransport` is a buffered request/response cURL egress transport and is
 *      STRICTLY FORBIDDEN for long-lived LLM SSE streams (`Anthropic\Transport`, `OpenAiCompatibleTransport`,
 *      and `AgentHub` PAMWS bypass Proxyma entirely).
 * 2. Tenant Schema Placement & Joint Claim (`ai_pxm.pxm_*`, 32 tables):
 *    - Placed in tenant DB `acc_<hex>` schema `ai_pxm` (`tenant_key = <account_id>:<company_id>`) so
 *      `ClaimSend::claimSendLocked()` + `OwnerAuthority` (`SqlConnectionParticipant` + `CommitLatch`) executes
 *      atomic single-DB joint claims with `vert_construction.cns_external_submissions` and `ai.*` guards.
 * 3. Mandatory Durable Safety Stack (`SafetyOptions` rejects any value other than `'mandatory'`):
 *    - `safety.{admission, budgets, health} === 'mandatory'` (zero stateless or NullAuthority bypass).
 * 4. SSRF IP Pinning & DNS-Rebinding Hardening (`DestinationPolicy` + `PhysicalHttpTransport`):
 *    - DNS resolved strictly outside `DB::transaction()`; port allowlist `[80, 443]`; blocks RFC1918, IMDS
 *      (`169.254.169.254`), CGNAT (`100.64.0.0/10`), Azure (`168.63.129.16`), ULA (`fc00::/7`), IPv4-mapped IPv6
 *      (`::ffff:0:0/96`), and NAT64 (`64:ff9b::/96`); pins resolved IP via `CURLOPT_CONNECT_TO` + `CURLOPT_RESOLVE`;
 *      enforces `CURLOPT_FOLLOWLOCATION = false` (`MAXREDIRS = 0`) and forbids `ProxyProtocol::Socks5h`.
 * 5. GOST TLS mTLS (`PR-PX1` in `P0.8`):
 *    - CA bundles in `tls.origin_bundles` & `tls.proxy_bundles` (Russian Trusted Root CA).
 *    - Client mTLS certs (`CURLOPT_PROXY_SSLCERT`/`CURLOPT_PROXY_SSLKEY` & `CURLOPT_SSLCERT`/`CURLOPT_SSLKEY`)
 *      and SPKI pins (`CURLOPT_PINNEDPUBLICKEY`) added by `PR-PX1` for `gost-egress-gateway` (Nginx + CryptoPro CSP 5.0);
 *      private key material lives strictly in dir-mounted `/run/secrets/ai-gateway/gost-mtls:ro` / Laravel encrypter.
 * 6. Dual Microsecond GCRA + 4-Scope Circuit Breaker (`pxm_route_health`, `pxm_route_target_health`,
 *    `pxm_target_health`, `pxm_profile_health`, `ProbeCoordinator::claim()` single-flight half-open probes).
 */
return [
    // Dedicated tenant DB connection with `search_path = ai_pxm, ext, pg_temp` (same `acc_<hex>` DB for joint claims).
    'connection' => env('PROXYMA_DB_CONNECTION', 'tenant_ai_pxm'),

    // Upstream PR-PX1 (`P0.8`): explicit target PG 19 schema alongside connection `search_path` (`0` objects in `public`).
    'schema' => env('PROXYMA_DB_SCHEMA', 'ai_pxm'),

    'table_prefix' => 'pxm_',

    // Runtime requests ALWAYS bind explicit `<account_id>:<company_id>` tenant keys; `TenantKey::SYSTEM` is fallback sentinel only.
    'default_tenant' => TenantKey::SYSTEM,

    'settings' => [
        'approved_providers' => [],
        'providers' => [],
    ],

    // Mandatory durable safety stack (Decision D2): SafetyOptions fails boot if any entry !== 'mandatory'.
    'safety' => [
        'admission' => 'mandatory',
        'budgets' => 'mandatory',
        'health' => 'mandatory',
    ],

    'transactions' => [
        'lock_timeout' => '2s',
        'statement_timeout' => '5s',
        'max_attempts' => 3,
    ],

    // Bounded admission queue (`QueueOptions` limits: maxPendingPerScope 1..64, ticketTtlMs 1..60000).
    'queue' => [
        'maxPendingPerScope' => 64,
        'ticketTtlMs' => 30000,
        'maxEligibleSkip' => 8,
        'retryMs' => 100,
        'maxOperationMs' => 3600000,
    ],

    'wire' => [
        'digest_key' => env('PROXYMA_WIRE_DIGEST_KEY', ''),
    ],

    'traffic_shares' => [
        'interactive_mcp' => 50,
        'omnichannel' => 30,
        'edo_and_webhooks' => 20,
    ],

    // 4-scope Circuit Breaker + exponential cooldown thresholds (`HealthOptions::fromArray()`).
    'health' => [
        'globalConsecutive' => 5,
        'globalBaseSeconds' => 1800,
        'globalCapSeconds' => 21600,
        'routeTargetConsecutive' => 5,
        'routeTargetMinSample' => 10,
        'routeTargetFailurePercent' => 60,
        'routeTargetWindowSeconds' => 600,
        'routeTargetBaseSeconds' => 300,
        'routeTargetCapSeconds' => 3600,
        'stableDecaySeconds' => 600,
        'corroborationWindowSeconds' => 300,
        'originCooldownSeconds' => 900,
    ],

    // Strictly `['route-origin', 'egress-origin']` (`ProxymaOptions::readCooldownScopes()`).
    'health_cooldown_scopes' => [
        'route-origin',
        'egress-origin',
    ],

    // Disabled here: pruning & maintenance execute via unified `WakeupDriver` / worker jobs.
    'scheduler' => [
        'enabled' => false,
    ],

    'maintenance' => [
        'batch_size' => 32,
        'retention_seconds' => 2592000, // 30 days
    ],

    // CA bundles (`TlsOptions`) + upstream `PR-PX1` (`P0.8`) GOST mTLS client cert paths (`CURLOPT_PROXY_SSLCERT/KEY`).
    'tls' => [
        'origin_bundles' => [
            '*.gosuslugi.ru' => '/etc/ssl/flexcrm/russian-trusted-root-ca.pem',
            '*.gge.ru' => '/etc/ssl/flexcrm/russian-trusted-root-ca.pem',
            '*.diadoc.ru' => '/etc/ssl/flexcrm/russian-trusted-root-ca.pem',
        ],
        'proxy_bundles' => [
            'gost-egress-gateway.internal' => '/etc/ssl/flexcrm/gost-egress-ca.pem',
        ],
        // Upstream PR-PX1 (`P0.8`): client mTLS cert/key paths mounted via dir-secret `/run/secrets/ai-gateway/gost-mtls:ro`.
        'proxy_client_certs' => [
            'gost-egress-gateway.internal' => [
                'cert_path' => env('PROXYMA_GOST_PROXY_CERT', '/run/secrets/ai-gateway/gost-mtls/client.crt'),
                'key_path' => env('PROXYMA_GOST_PROXY_KEY', '/run/secrets/ai-gateway/gost-mtls/client.key'),
            ],
        ],
        'origin_client_certs' => [],
    ],

    'extensions' => [
        'approved_providers' => [
            'flexcrm.egress' => \ExternalEgress\Infrastructure\Proxyma\FlexCrmEgressExtensionProvider::class,
        ],
        'providers' => ['flexcrm.egress'],
        'policy_definitions' => [],
        'route_strategies' => [],
        'outcome_policies' => [],
        'route_filters' => [],
        'budget_contributors' => [],
        'locked_admission_guards' => [],
        'observers' => [],
    ],

    // Arbitrary string-keyed maps validated by `PolicyOptions::fromArray()` (no unknown top-level keys!).
    'policy' => [
        'panel_key' => 'flexcrm.ai_egress',
        'project_defaults' => [
            'ssrf_ip_pinning' => true,                // `CURLOPT_CONNECT_TO` + `CURLOPT_RESOLVE`
            'follow_redirects' => false,              // `CURLOPT_FOLLOWLOCATION = false`, `MAXREDIRS = 0`
            'forbid_socks5h' => true,                 // Prevents remote proxy DNS resolution bypass
            'allowed_ports' => [80, 443],
            'dns_outside_transaction' => true,
            'gcra_precision' => 'microsecond',        // Dual `reserve_debt` / `send_debt`
            'retry_after_min_seconds' => 1,
            'retry_after_max_seconds' => 86400,
            'retry_after_fallback_seconds' => 60,
            'half_open_probe_lease_seconds' => 60,
            'llm_sse_streaming_allowed' => false,     // EXPLICITLY NEVER FOR LLM SSE!
        ],
        'panel_defaults' => [
            'flexcrm.ai_egress' => [
                'connect_timeout_ms' => 2000,
                'request_timeout_ms' => 15000,
                'max_response_bytes' => 10_485_760, // 10 MiB buffered ceiling
            ],
        ],
        'hard_bounds' => [
            'llm_sse_streaming_allowed' => false,
            'follow_redirects' => false,
            'forbid_socks5h' => true,
            'ssrf_ip_pinning' => true,
            'max_request_timeout_ms' => 30000,
        ],
    ],
];
