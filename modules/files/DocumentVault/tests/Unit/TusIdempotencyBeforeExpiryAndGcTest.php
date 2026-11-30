<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Tests;

use DateTimeImmutable;
use FlexCrm\Modules\DocumentVault\Application\Gc\Actions\DeleteExpiredBlobAction;
use FlexCrm\Modules\DocumentVault\Application\Upload\Actions\CommitScannedBlobAction;
use FlexCrm\Modules\DocumentVault\Application\Upload\Actions\CompleteTusUploadAction;
use FlexCrm\Modules\DocumentVault\Application\Upload\Actions\ScanStagedUploadAction;
use FlexCrm\Modules\DocumentVault\Contracts\BlobDeletion;
use FlexCrm\Modules\DocumentVault\Contracts\BlobGcRepository;
use FlexCrm\Modules\DocumentVault\Contracts\BlobObjectDeletion;
use FlexCrm\Modules\DocumentVault\Contracts\BlobUploadRepository;
use FlexCrm\Modules\DocumentVault\Contracts\ContentAddressStore;
use FlexCrm\Modules\DocumentVault\Contracts\EncryptedObjectWriter;
use FlexCrm\Modules\DocumentVault\Contracts\TusStaging;
use FlexCrm\Modules\DocumentVault\Contracts\TusUploadRepository;
use FlexCrm\Modules\DocumentVault\Contracts\UploadScanner;
use FlexCrm\Modules\DocumentVault\Contracts\VaultKeyManagement;
use FlexCrm\Modules\DocumentVault\Domain\Custody\BlobRetention;
use FlexCrm\Modules\DocumentVault\Domain\Upload\UploadRefusal;
use Illuminate\Contracts\Auth\Access\Authorizable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class TusIdempotencyBeforeExpiryAndGcTest extends TestCase
{
    public function testReplayReturnsReceiptWithoutReadingOrScanningBytes(): void
    {
        $scope = FilesTestScope::vault();
        $actor = $this->createStub(Authorizable::class);
        $receipt = ['node_id' => 'node', 'revision_id' => 'rev'];
        $uploads = $this->createMock(TusUploadRepository::class);
        $uploads->expects(self::once())->method('prepare')->with($scope, $actor, 'upload', 'commit-key')->willReturn($receipt);
        $uploads->expects(self::never())->method('complete');
        self::assertSame($receipt, $this->action($uploads)->execute($scope, $actor, 'upload', 'commit-key'));
    }

    public function testNewExpiredUploadReturnsNonRetryable422(): void
    {
        $uploads = $this->createMock(TusUploadRepository::class);
        $uploads->expects(self::once())->method('prepare')->willThrowException(new UploadRefusal('upload_session_expired', 422));
        $uploads->expects(self::never())->method('complete');
        try {
            $this->action($uploads)->execute(FilesTestScope::vault(), $this->createStub(Authorizable::class), 'upload', 'new-key');
            self::fail('Expired upload was accepted.');
        } catch (UploadRefusal $failure) {
            self::assertSame(422, $failure->status);
            self::assertSame('upload_session_expired', $failure->problem);
        }
    }

    public function testGcRejectsGraceEquality(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new BlobRetention(216, 217);
    }

    public function testGcRejectsYoungerBlobAndFutureDeleteDeadline(): void
    {
        $now = new DateTimeImmutable('2026-01-20T12:00:00Z');
        $retention = new BlobRetention(217, 217);
        self::assertFalse($retention->permitsDelete($now, $now->modify('-1 second'), $now->modify('-216 hours')));
        self::assertFalse($retention->permitsDelete($now, $now, $now->modify('-218 hours')));
        self::assertTrue($retention->permitsDelete($now, $now->modify('-1 second'), $now->modify('-217 hours')));
    }

    public function testGcFinalizesOnlyAfterStorageConfirmsAbsence(): void
    {
        $scope = FilesTestScope::vault();
        $now = new DateTimeImmutable();
        $blob = new BlobDeletion('id', 'key', 'vaulter_s3', 'version');
        $calls = [];
        $repo = $this->createMock(BlobGcRepository::class);
        $repo->expects(self::once())->method('claim')->with($scope, 'id', $now)->willReturnCallback(static function () use (&$calls, $blob) {
            $calls[] = 'phase-1-committed';

            return $blob;
        });
        $repo->expects(self::once())->method('finish')->with($scope, $blob)->willReturnCallback(static function () use (&$calls): bool {
            $calls[] = 'phase-3-committed';

            return true;
        });
        $objects = $this->createMock(BlobObjectDeletion::class);
        $objects->expects(self::once())->method('delete')->with($blob)->willReturnCallback(static function () use (&$calls): void {
            $calls[] = 'object-delete';
        });
        $objects->expects(self::once())->method('exists')->with($blob)->willReturnCallback(static function () use (&$calls): bool {
            $calls[] = 'object-absent';

            return false;
        });
        self::assertTrue((new DeleteExpiredBlobAction($repo, $objects))->execute($scope, 'id', $now));
        self::assertSame(['phase-1-committed', 'object-delete', 'object-absent', 'phase-3-committed'], $calls);
    }

    public function testGcRetainsIntentIfObjectIsStillVisible(): void
    {
        $repo = $this->createMock(BlobGcRepository::class);
        $repo->method('claim')->willReturn(new BlobDeletion('id', 'key', 'vaulter_s3', 'version'));
        $repo->expects(self::never())->method('finish');
        $objects = $this->createStub(BlobObjectDeletion::class);
        $objects->method('exists')->willReturn(true);

        self::assertFalse((new DeleteExpiredBlobAction($repo, $objects))->execute(FilesTestScope::vault(), 'id', new DateTimeImmutable()));
    }

    private function action(TusUploadRepository $uploads): CompleteTusUploadAction
    {
        $staging = $this->createMock(TusStaging::class);
        $staging->expects(self::never())->method('open');
        $scanner = $this->createMock(UploadScanner::class);
        $scanner->expects(self::never())->method('inspect');
        $storage = $this->createMock(BlobUploadRepository::class);
        $storage->expects(self::never())->method('reserve');

        return new CompleteTusUploadAction($uploads, $staging, new ScanStagedUploadAction($scanner), new CommitScannedBlobAction(
            $storage,
            $this->createStub(EncryptedObjectWriter::class),
            $this->createStub(ContentAddressStore::class),
            $this->createStub(VaultKeyManagement::class),
        ));
    }
}
