<?php

declare(strict_types=1);

use Proxyma\Domain\Policy\TenantKey;

$gostSecrets = '/run/secrets/ai/gost-mtls';
$russianCa = $gostSecrets.'/russian-trusted-root.pem';

return [
    // Dedicated tenant DB connection with `search_path = ai_pxm, ext, pg_temp` (same `acc_<hex>` DB for joint claims).
    'connection' => 'tenant_ai_pxm',

    // Upstream PR-PX1 (`P0.8`): explicit target PG 19 schema alongside connection `search_path` (`0` objects in `public`).
    'schema' => 'ai_pxm',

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

    'tls' => [
        'origin_bundles' => array_fill_keys([
            'gosuslugi.ru', 'ecpe.gosuslugi.ru', 'gge.ru', 'ecpe.gge.ru', 'diadoc.ru', 'api.diadoc.ru',
            'diadoc-api.kontur.ru', 'online.sbis.ru', 'zakupki.gov.ru',
        ], $russianCa),
        'proxy_bundles' => ['gost-egress-gateway.internal' => $gostSecrets.'/proxy-ca.pem'],
        'proxy_client_certs' => [
            'gost-egress-gateway.internal' => [
                'cert_path' => $gostSecrets.'/client.crt',
                'key_path' => $gostSecrets.'/client.key',
            ],
        ],
        'origin_client_certs' => [],
    ],

    'extensions' => [
        'approved_providers' => [],
        'providers' => [],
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
            'tenant_account_id' => env('FLEXCRM_AI_TENANT_ACCOUNT_ID'),
            'tenant_incarnation' => env('FLEXCRM_AI_TENANT_INCARNATION'),
            'tenant_resource_ref' => env('FLEXCRM_AI_TENANT_RESOURCE_REF'),
            'tenant_recovery_generation' => env('FLEXCRM_AI_TENANT_RECOVERY_GENERATION'),
            'wire_key_directory' => env('FLEXCRM_WIRE_KEY_DIRECTORY', '/run/secrets/ai/wire'),
            'receipt_key_directory' => env('PROXYMA_WEBHOOK_RECEIPT_KEY_DIRECTORY', '/run/secrets/ai/proxyma'),
            'metering_receipt_directory' => env('CONTROLLM_RECEIPT_DIRECTORY', dirname(__DIR__).'/storage/app/controllm/receipts'),
            'metering_central_origin' => env('FLEXCRM_CENTRAL_WIRE_ORIGIN'),
            'construction_routes' => [
                'gge_ecpe' => ['host' => 'ecpe.gge.ru', 'submit' => env('PROXYMA_GGE_SUBMIT_PATH'), 'status' => env('PROXYMA_GGE_STATUS_PATH')],
                'diadoc' => ['host' => 'diadoc-api.kontur.ru', 'submit' => env('PROXYMA_DIADOC_SUBMIT_PATH'), 'status' => env('PROXYMA_DIADOC_STATUS_PATH')],
                'sbis' => ['host' => 'online.sbis.ru', 'submit' => env('PROXYMA_SBIS_SUBMIT_PATH'), 'status' => env('PROXYMA_SBIS_STATUS_PATH')],
                'eis_44fz' => ['host' => 'zakupki.gov.ru', 'submit' => env('PROXYMA_EIS_SUBMIT_PATH'), 'status' => env('PROXYMA_EIS_STATUS_PATH')],
            ],
            'ukep_verifier' => env('PROXYMA_UKEP_VERIFIER'),
            'ssrf_ip_pinning' => true,                // `CURLOPT_CONNECT_TO` + `CURLOPT_RESOLVE`
            'follow_redirects' => false,              // `CURLOPT_FOLLOWLOCATION = false`, `MAXREDIRS = 0`
            'forbid_socks5h' => true,                 // Prevents remote proxy DNS resolution bypass
            'allowed_ports' => [443],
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
