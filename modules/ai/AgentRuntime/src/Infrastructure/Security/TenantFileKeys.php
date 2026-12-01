<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\Security;

use FlexCrm\Modules\AgentRuntime\Application\Ports\TenantKeys;
use FlexCrm\Modules\AgentRuntime\Contracts\{RuntimeFailure, RuntimePrincipal};

final readonly class TenantFileKeys implements TenantKeys
{
    public function __construct(private string $directory) {}

    public function key(RuntimePrincipal $tenant, string $purpose, int $version): string
    {
        $account = $tenant->scope->accountId;
        if ($this->directory === '' || !preg_match('/\A[0-9a-f-]{36}\z/', $account)
            || !in_array($purpose, ['pii', 'preview', 'blind', 'erasure'], true) || $version < 1) {
            throw new RuntimeFailure(503, 'tenant_keys_unavailable');
        }
        $path = rtrim($this->directory, '/').'/'.$account.'/'.$purpose.'.'.$version;
        $bytes = is_readable($path) ? file_get_contents($path, length: 33) : false;
        if ($bytes === false || strlen($bytes) !== 32) {
            throw new RuntimeFailure(503, 'tenant_keys_unavailable');
        }

        return $bytes;
    }
}
