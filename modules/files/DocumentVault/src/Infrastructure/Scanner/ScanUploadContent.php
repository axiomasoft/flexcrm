<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Scanner;

use DateTimeImmutable;
use FlexChassis\Kernel\Database\LocalPortTransactionGuard;
use FlexCrm\Modules\DocumentVault\Contracts\StagedUpload;
use FlexCrm\Modules\DocumentVault\Contracts\UploadScanner;
use FlexCrm\Modules\DocumentVault\Contracts\UploadScanVerdict;
use Illuminate\Database\DatabaseManager;
use Throwable;
use Vaulter\Media\Content\ClamAvContentScanner;
use Vaulter\Media\Content\ScanInput;
use Vaulter\Media\Content\ScanResult;
use Vaulter\Media\Contracts\Cas\ContentScanner;
use Vaulter\Media\Enums\Cas\ScanVerdict;

final readonly class ScanUploadContent implements ContentScanner, UploadScanner
{
    public function __construct(private ClamAvContentScanner $scanner, private DatabaseManager $database) {}

    public function key(): string
    {
        return $this->scanner->key();
    }

    public function version(): string
    {
        return '1.5.5';
    }

    public function inspect(StagedUpload $staged, string $upload, string $company, string $drive, DateTimeImmutable $deadline): UploadScanVerdict
    {
        $stream = null;
        try {
            $stream = $staged->readStream();
            $verdict = $this->scan(new ScanInput(
                $stream,
                $upload,
                $upload,
                $drive,
                $company,
                'tenant:'.$company,
                $staged->sha256(),
                $staged->sizeBytes(),
                $staged->detectedMime(),
                $this->version(),
                'flexcrm-av-v1',
                $deadline,
            ))->verdict;

            return match ($verdict) {
                ScanVerdict::Clean => UploadScanVerdict::Clean,
                ScanVerdict::Infected => UploadScanVerdict::Infected,
                default => UploadScanVerdict::Unavailable,
            };
        } catch (Throwable) {
            return UploadScanVerdict::Unavailable;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    public function scan(ScanInput $input): ScanResult
    {
        LocalPortTransactionGuard::refuseInsideTransaction($this->database->connection('pgsql'), self::class, __FUNCTION__);

        try {
            $actual = $this->scanner->version();
            return $this->scanner->scan(new ScanInput(
                $input->stream, $input->revisionId, $input->blobId, $input->driveId, $input->tenantId,
                $input->scopeKey, $input->sha256, $input->size, $input->detectedMime, $actual, $input->policyVersion, $input->deadline,
            ));
        } catch (Throwable) {
            return new ScanResult(ScanVerdict::Failed, 'scanner_unavailable', true);
        }
    }
}
