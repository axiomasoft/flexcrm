<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Tests;

use DateTimeImmutable;
use FlexCrm\Modules\DocumentVault\Application\Upload\Actions\ScanStagedUploadAction;
use FlexCrm\Modules\DocumentVault\Contracts\StagedUpload;
use FlexCrm\Modules\DocumentVault\Contracts\UploadScanner;
use FlexCrm\Modules\DocumentVault\Contracts\UploadScanVerdict;
use FlexCrm\Modules\DocumentVault\Domain\Upload\UploadRefusal;
use FlexCrm\Modules\DocumentVault\Infrastructure\Scanner\ScanUploadContent;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Vaulter\Media\Cas\StagedTempObject;
use Vaulter\Media\Content\ClamAvContentScanner;

final class ClamAvFailClosedAndEicarTest extends TestCase
{
    public function testInfectedStageIsDiscardedBeforeAnyBlobCommit(): void
    {
        $sample = 'X5O!P%@AP[4\\PZX54(P^)7CC)7}$EICAR-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*';
        $scanner = $this->createMock(UploadScanner::class);
        $scanner->expects(self::once())->method('inspect')->willReturnCallback(static function (StagedUpload $staged) use ($sample): UploadScanVerdict {
            $stream = $staged->readStream();
            try {
                self::assertSame($sample, stream_get_contents($stream));
            } finally {
                fclose($stream);
            }

            return UploadScanVerdict::Infected;
        });

        $this->assertRefusal($scanner, 422, 'malware_detected', $sample);
    }

    public function testUnavailableUnixSocketReturns503AndDiscardsStage(): void
    {
        $database = $this->createStub(DatabaseManager::class);
        $database->method('connection')->willReturn($this->createStub(Connection::class));
        $scanner = new ScanUploadContent(new ClamAvContentScanner('unix:///nonexistent/clamd.ctl', 1), $database);

        $this->assertRefusal($scanner, 503, 'malware_scan_unavailable', 'bytes');
    }

    public function testCancelledScanReturns503AndDiscardsStage(): void
    {
        $scanner = $this->createStub(UploadScanner::class);
        $scanner->method('inspect')->willThrowException(new RuntimeException('ECANCELED', 125));

        $this->assertRefusal($scanner, 503, 'malware_scan_unavailable', 'bytes');
    }

    private function assertRefusal(UploadScanner $scanner, int $status, string $problem, string $bytes): void
    {
        $path = tempnam(sys_get_temp_dir(), 'p51-test-');
        file_put_contents($path, $bytes);
        $inner = new StagedTempObject($path, hash('sha256', $bytes), strlen($bytes));
        $stage = new class($inner) implements StagedUpload {
            public function __construct(private StagedTempObject $inner) {}

            public function readStream(): mixed
            {
                return $this->inner->readStream();
            }

            public function sha256(): string
            {
                return $this->inner->sha256();
            }

            public function sizeBytes(): int
            {
                return $this->inner->sizeBytes();
            }

            public function detectedMime(): ?string
            {
                return null;
            }

            public function discard(): void
            {
                $this->inner->discard();
            }
        };

        try {
            (new ScanStagedUploadAction($scanner))->execute($stage, 'upload', 'company', 'drive', new DateTimeImmutable('+5 seconds'));
            self::fail('Malware scan admitted an unsafe stage.');
        } catch (UploadRefusal $failure) {
            self::assertSame($status, $failure->status);
            self::assertSame($problem, $failure->problem);
            self::assertFileDoesNotExist($path);
        } finally {
            $stage->discard();
        }
    }
}
