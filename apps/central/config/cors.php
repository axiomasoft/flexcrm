<?php

declare(strict_types=1);

return [
    'paths' => ['api/v1/*', 'sanctum/csrf-cookie', 'broadcasting/auth', 'broadcasting/user-auth', 'mcp/v1', 'mcp/v1/*'],
    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
    'allowed_origins' => array_values(array_filter(
        array_map('trim', explode(',', (string) env('CORS_ALLOWED_ORIGINS', 'https://app.flex1.ru'))),
        static fn (string $value): bool => preg_match('#\Ahttps?://[a-zA-Z0-9.-]+(?::[0-9]{1,5})?\z#', $value) === 1,
    )),
    'allowed_origins_patterns' => array_values(array_filter(array_map(
        static function (string $pattern): ?string {
            $pattern = trim($pattern);
            if ($pattern === '') {
                return null;
            }
            $regex = @preg_match($pattern, '') !== false ? $pattern : '#'.$pattern.'#';

            return @preg_match($regex, '') !== false ? $regex : null;
        },
        preg_split('/,(?![^{]*})/', (string) env('CORS_ALLOWED_ORIGIN_PATTERNS', '')) ?: [],
    ))),
    'allowed_headers' => [
        'Accept', 'Authorization', 'Content-Type', 'X-XSRF-TOKEN', 'X-Requested-With', 'X-Active-Role-Id',
        'X-Company-Id', 'FlexCrm-Active-Role', 'FlexCrm-Company-Id', 'FlexCrm-UI-Version', 'Idempotency-Key', 'If-Match', 'traceparent', 'tracestate', 'Mcp-Method', 'Mcp-Name',
        'MCP-Protocol-Version',
    ],
    'exposed_headers' => [
        'ETag', 'Retry-After', 'FlexCrm-Idempotency-Replayed', 'X-RateLimit-Limit', 'X-RateLimit-Remaining',
        'X-RateLimit-Reset', 'traceparent',
    ],
    'max_age' => 600,
    'supports_credentials' => true,
];
