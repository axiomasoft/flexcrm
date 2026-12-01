<?php

declare(strict_types=1);

return [
    'connection' => 'central',
    'schema' => 'ai_metering',
    'rate_card_keys' => json_decode((string) env('CONTROLLM_ED25519_PUBLIC_KEYS', '{}'), true, flags: JSON_THROW_ON_ERROR),
    'model_limits' => json_decode((string) env('CONTROLLM_MODEL_LIMITS', '{}'), true, flags: JSON_THROW_ON_ERROR),
    'credits_per_usd' => (string) env('CONTROLLM_CREDITS_PER_USD', '100'),
    'meter_id' => env('CONTROLLM_METER_ID'),
    'monthly_feature' => 'ai.credits.monthly',
    'topup_feature' => 'ai.credits.topup_pool',
    'overdraft_consents' => json_decode((string) env('CONTROLLM_OVERDRAFT_CONSENTS', '{}'), true, flags: JSON_THROW_ON_ERROR),
    'overdraft_consent' => 'ai.overdraft_consent',
    'wire_key_directory' => env('FLEXCRM_WIRE_KEY_DIRECTORY', '/run/secrets/central/wire'),
];
