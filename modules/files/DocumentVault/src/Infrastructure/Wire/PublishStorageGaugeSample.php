<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Wire;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireReceipt;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireOperation;
use FlexCrm\Modules\DocumentVault\Domain\StorageGauge\StorageGauge;
use InvalidArgumentException;

final readonly class PublishStorageGaugeSample
{
    public function __construct(private WireClient $wire) {}

    public function execute(
        WireContext $context,
        string $operationId,
        string $idempotencyKey,
        DateTimeImmutable $sampledAt,
        string $sequence,
        string $activeWindow,
        string $legalHoldWindow,
        StorageGauge $gauge,
    ): WireReceipt {
        if ($context->issuerCell !== 'files' || $context->audienceCell !== 'central') {
            throw new InvalidArgumentException('Storage gauges require a Files-to-Central wire context.');
        }

        return $this->wire->call(
            new WireOperation('cp.entitlements.record_storage_sample', 'POST', '/internal/v1/entitlements/record-storage-sample', accountLevel: true),
            $context,
            $operationId,
            $idempotencyKey,
            json_encode([
                'account_id' => $context->accountId,
                'sampled_at' => $sampledAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
                'source_seq' => $sequence,
                'active_window_id' => $activeWindow,
                'legal_hold_window_id' => $legalHoldWindow,
                'active_bytes_str' => (string) $gauge->activeBytes,
                'legal_hold_bytes_str' => (string) $gauge->legalHoldBytes,
            ], JSON_THROW_ON_ERROR),
        );
    }
}
