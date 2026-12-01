<?php

declare(strict_types=1);

use FlexCrm\Modules\AgentRuntime\Infrastructure\Agentools\FlexCrmDisclosurePolicy;
use FlexCrm\Modules\AgentRuntime\Infrastructure\ModelTransports\{AdmittedModelDispatchContext, ModelTransportRouter};
use FlexCrm\Modules\AgentRuntime\Infrastructure\Security\AgentTelemetryProjection;

return [
    'database' => ['connection' => 'pgsql', 'schema' => 'ai_agt', 'host_overlay_schema' => 'ai'],
    'host_bindings' => [
        'platform_factory' => env('AI_AGENTOOLS_HOST_FACTORY'),
        'access' => env('AI_AGENT_ACCESS_AUTHORITY'),
        'pii_names' => env('AI_AGENT_PII_NAME_SOURCE'),
        'metered_model' => env('AI_AGENT_METERED_MODEL_BACKEND', ModelTransportRouter::class),
        'model_dispatch' => env('AI_AGENT_MODEL_DISPATCH_CONTEXT', AdmittedModelDispatchContext::class),
    ],
    'transports' => [
        'agenthub' => [
            'endpoint' => env('AGENTHUB_BASE_URL', 'http://agent-hub:8080/v1'),
            'api_key_file' => env('AGENTHUB_API_KEY_FILE', '/run/secrets/ai/agenthub_api_key'),
            'use_proxyma' => false,
        ],
        'rf_local' => [
            'endpoint' => env('RF_LLM_BASE_URL'),
            'api_key_file' => env('RF_LLM_API_KEY_FILE', '/run/secrets/ai/rf_llm_api_key'),
            'deployment' => env('AI_RF_LLM_DEPLOYMENT'),
            'use_proxyma' => false,
        ],
        'anthropic_native' => [
            'endpoint' => env('ANTHROPIC_BASE_URL', 'https://api.anthropic.com'),
            'api_key_file' => env('ANTHROPIC_API_KEY_FILE', '/run/secrets/ai/anthropic_api_key'),
            'use_proxyma' => false,
        ],
    ],
    'confirmation_gate' => [
        'ttl_seconds' => 300,
        'replay_ttl_seconds' => 86_400,
        'allowed_channels' => ['ui', 'voice', 'api', 'mcp', 'chat'],
        'issuer' => env('AI_APPROVAL_ISSUER', ''),
        'audience' => env('AI_APPROVAL_AUDIENCE', ''),
        'keys' => array_filter([
            'current' => env('AI_APPROVAL_PUBLIC_KEY'),
            'previous' => env('AI_APPROVAL_PREVIOUS_PUBLIC_KEY'),
        ]),
        'tenant' => [
            'account_id' => env('FLEXCRM_AI_TENANT_ACCOUNT_ID'),
            'incarnation' => env('FLEXCRM_AI_TENANT_INCARNATION'),
            'resource_ref' => env('FLEXCRM_AI_TENANT_RESOURCE_REF'),
            'recovery_generation' => env('FLEXCRM_AI_TENANT_RECOVERY_GENERATION'),
        ],
    ],
    'pii_gateway' => [
        'key_dir' => env('AI_PII_KEY_DIR', '/run/secrets/ai/tenant-keys'),
        'ner_endpoint' => env('AI_RF_NER_URL', 'http://knowkit-docling:8091/ner'),
        'ner_host' => 'knowkit-docling',
        'placeholder_max_bytes' => 48,
        'default_ttl_days' => 30,
        'max_ttl_days' => 90,
        'default_egress_mode' => 'rf_local_only',
        'telemetry_projection' => AgentTelemetryProjection::class,
    ],
    'disclosure_policy' => [
        'policy' => FlexCrmDisclosurePolicy::class,
        'sensitive_mode' => 'buffered',
    ],
    'run_delegations' => [
        'table' => 'ai.v_ai_run_delegations',
        'secret_bytes' => 32,
        'max_ttl_seconds' => 900,
        'max_uses' => 16,
        'auto_renew_on_expiry' => false,
    ],
];
