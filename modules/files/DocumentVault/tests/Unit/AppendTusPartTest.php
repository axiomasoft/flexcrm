<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Tests;

use FlexCrm\Modules\DocumentVault\Application\Upload\Actions\AppendTusPartAction;
use FlexCrm\Modules\DocumentVault\Contracts\TusPartRepository;
use FlexCrm\Modules\DocumentVault\Contracts\TusPartStorage;
use FlexCrm\Modules\DocumentVault\Contracts\TusPart;
use FlexCrm\Modules\DocumentVault\Domain\Upload\UploadRefusal;
use Illuminate\Contracts\Auth\Access\Authorizable;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class AppendTusPartTest extends TestCase
{
    public function testChunkWriteHappensBetweenIntentAndOffsetCommit(): void
    {
        $scope = FilesTestScope::vault();
        $actor = $this->createStub(Authorizable::class);
        $bytes = 'bytes';
        $part = new TusPart($scope->companyId(), 'upload', 1, 0, 5, hash('sha256', $bytes));
        $calls = [];
        $repository = $this->createMock(TusPartRepository::class);
        $repository->expects(self::once())->method('reserve')->with($scope, $actor, 'upload', 0, 5, $part->sha256)
            ->willReturnCallback(static function () use ($part, &$calls): TusPart {
                $calls[] = 'reserve';

                return $part;
            });
        $repository->expects(self::once())->method('acknowledge')->with($scope, $actor, $part)
            ->willReturnCallback(static function () use (&$calls): int {
                $calls[] = 'acknowledge';

                return 5;
            });
        $storage = $this->createMock(TusPartStorage::class);
        $storage->expects(self::once())->method('write')->with($part, $bytes)->willReturnCallback(static function () use (&$calls): void {
            $calls[] = 'write';
        });
        $body = $this->body($bytes);
        try {
            self::assertSame(5, (new AppendTusPartAction($repository, $storage))->execute($scope, $actor, 'upload', 0, $body));
            self::assertSame(['reserve', 'write', 'acknowledge'], $calls);
        } finally {
            fclose($body);
        }
    }

    public function testRemoteWriteFailureKeepsTheOffsetUnchanged(): void
    {
        $repo = $this->createMock(TusPartRepository::class);
        $repo->method('reserve')->willReturn(new TusPart(FilesTestScope::COMPANY, 'upload', 1, 0, 5, hash('sha256', 'bytes')));
        $repo->expects(self::never())->method('acknowledge');
        $storage = $this->createStub(TusPartStorage::class);
        $storage->method('write')->willThrowException(new RuntimeException('ambiguous write'));
        $body = $this->body('bytes');
        try {
            $this->expectException(RuntimeException::class);
            (new AppendTusPartAction($repo, $storage))->execute(FilesTestScope::vault(), $this->createStub(Authorizable::class), 'upload', 0, $body);
        } finally {
            fclose($body);
        }
    }

    public function testOversizedChunkIsRejectedBeforeReservingAnIntent(): void
    {
        $repo = $this->createMock(TusPartRepository::class);
        $repo->expects(self::never())->method('reserve');
        $body = $this->body(str_repeat('a', TusPart::MAX_BYTES + 1));
        try {
            (new AppendTusPartAction($repo, $this->createStub(TusPartStorage::class)))->execute(
                FilesTestScope::vault(), $this->createStub(Authorizable::class), 'upload', 0, $body,
            );
            self::fail('Oversized chunk was admitted.');
        } catch (UploadRefusal $failure) {
            self::assertSame(413, $failure->status);
        } finally {
            fclose($body);
        }
    }

    /** @return resource */
    private function body(string $bytes): mixed
    {
        $body = fopen('php://temp', 'w+b');
        fwrite($body, $bytes);
        rewind($body);

        return $body;
    }
}
