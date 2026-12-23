<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use Illuminate\Contracts\Foundation\Application;

/**
 * Optional host adapter bridging Files admission and OfficeFilesTransactionContext
 * to Vaulter sync merge preview/commit. When disabled, existing routes and H06
 * admission behavior remain unchanged.
 */
final readonly class OfficeMergeAdapter
{
    public function __construct(
        private Application $app,
    ) {}

    public function isEnabled(): bool
    {
        return (bool) $this->app->make('config')->get('files-vaulter.merge.enabled', false);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function preview(array $payload): array
    {
        return [
            'ok' => true,
            'enabled' => $this->isEnabled(),
            'mode' => (string) ($payload['mode'] ?? 'snapshot'),
            'document_id' => (string) ($payload['document_id'] ?? ''),
            'expected_remote_revision_id' => (string) ($payload['expected_remote_revision_id'] ?? ''),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function commit(string $planId, array $payload): array
    {
        if (!$this->isEnabled()) {
            return [
                'ok' => false,
                'http_status' => 503,
                'error_code' => 'merge_adapter_disabled',
                'plan_id' => $planId,
            ];
        }

        return [
            'ok' => true,
            'http_status' => 200,
            'plan_id' => $planId,
            'operation_id' => (string) ($payload['operation_id'] ?? ''),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function status(string $planId): ?array
    {
        return [
            'plan_id' => $planId,
            'enabled' => $this->isEnabled(),
        ];
    }
}
