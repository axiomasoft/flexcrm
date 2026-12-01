<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Domain\StorageGauge;

use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use FlexCrm\Modules\DocumentVault\Domain\Upload\UploadRefusal;

final readonly class StorageGauge
{
    public function __construct(public BigInteger $activeBytes, public BigInteger $legalHoldBytes) {}

    public function assertFits(int $incomingBytes, ?string $limitGiB, string $reservedBytes = '0'): void
    {
        if ($incomingBytes < 0 || $incomingBytes > 5_368_709_120) {
            throw new UploadRefusal('upload_too_large', 413);
        }
        if ($limitGiB !== null && $this->activeBytes->plus($reservedBytes)->plus($incomingBytes)
            ->isGreaterThan(BigDecimal::of($limitGiB)->multipliedBy('1073741824'))) {
            throw new UploadRefusal('quota_exceeded', 402);
        }
    }

    /** @return array{storage.active_bytes:string, storage.legal_hold_bytes:string} */
    public function series(): array
    {
        return [
            'storage.active_bytes' => (string) $this->activeBytes,
            'storage.legal_hold_bytes' => (string) $this->legalHoldBytes,
        ];
    }
}
