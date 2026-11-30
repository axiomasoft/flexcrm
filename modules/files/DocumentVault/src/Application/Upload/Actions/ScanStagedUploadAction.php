<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Upload\Actions;

use DateTimeImmutable;
use FlexCrm\Modules\DocumentVault\Contracts\StagedUpload;
use FlexCrm\Modules\DocumentVault\Contracts\UploadScanner;
use FlexCrm\Modules\DocumentVault\Contracts\UploadScanVerdict;
use FlexCrm\Modules\DocumentVault\Domain\Upload\UploadRefusal;
use Throwable;

final readonly class ScanStagedUploadAction
{
    public function __construct(private UploadScanner $scanner) {}

    public function execute(StagedUpload $staged, string $upload, string $company, string $drive, DateTimeImmutable $deadline): void
    {
        try {
            $verdict = $this->scanner->inspect($staged, $upload, $company, $drive, $deadline);
        } catch (Throwable) {
            $verdict = UploadScanVerdict::Unavailable;
        }
        if ($verdict === UploadScanVerdict::Clean) {
            return;
        }

        $staged->discard();
        throw match ($verdict) {
            UploadScanVerdict::Infected => new UploadRefusal('malware_detected', 422),
            default => new UploadRefusal('malware_scan_unavailable', 503),
        };
    }
}
