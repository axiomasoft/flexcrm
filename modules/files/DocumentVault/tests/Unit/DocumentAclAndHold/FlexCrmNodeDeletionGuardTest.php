<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Tests;

use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FlexCrmNodeDeletionGuard;
use FlexCrm\Modules\DocumentVault\Domain\LegalHold\LegalHoldRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\DrivePurgeUploadGuard;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Database\VaulterDatabase;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\DriveContext;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\NodeDeletionBlockedException;

final class FlexCrmNodeDeletionGuardTest extends TestCase
{
    private const string COMPANY = '01900000-0000-7000-8000-000000000001';
    private const string DRIVE = '01900000-0000-7000-8000-000000000002';
    private const string NODE = '01900000-0000-7000-8000-000000000003';

    /** @return iterable<array{string, list<string>}> */
    public static function operations(): iterable
    {
        yield ['node.trash', [self::NODE]];
        yield ['node.purge', [self::NODE]];
        yield ['drive.delete', []];
        yield ['drive.purge', []];
        yield ['revision.delete', [self::NODE]];
    }

    #[DataProvider('operations')]
    public function testGuardReturnsLockedForALegalHold(string $operation, array $nodes): void
    {
        $holds = $this->createMock(LegalHoldRepository::class);
        $holds->expects(self::once())->method('blocksDeletion')->with(self::COMPANY, self::DRIVE, $nodes)->willReturn(true);

        try {
            $this->guard($holds)->assertCanDelete(new DriveContext(self::COMPANY, self::DRIVE, $nodes, $operation));
            self::fail('Guard allowed a held operation.');
        } catch (NodeDeletionBlockedException $error) {
            self::assertSame(423, $error->httpStatus());
            self::assertStringContainsString('legal_hold_active', $error->getMessage());
        }
    }

    public function testMissingTrustedTenantDoesNotQueryTheLedger(): void
    {
        $holds = $this->createMock(LegalHoldRepository::class);
        $holds->expects(self::never())->method('blocksDeletion');
        $this->expectException(NodeDeletionBlockedException::class);
        $this->guard($holds)->assertCanDelete(new DriveContext(null, self::DRIVE, [], 'drive.purge'));
    }

    public function testUnverifiableTransactionFailsClosed(): void
    {
        $holds = $this->createMock(LegalHoldRepository::class);
        $holds->expects(self::once())->method('blocksDeletion')->willThrowException(new LogicException());
        $this->expectExceptionMessage('legal_hold_custody_unavailable');
        $this->guard($holds)->assertCanDelete(new DriveContext(self::COMPANY, self::DRIVE, [], 'drive.purge'));
    }

    public function testVerifiedUnheldDriveCanProceed(): void
    {
        $holds = $this->createMock(LegalHoldRepository::class);
        $holds->expects(self::once())->method('blocksDeletion')->willReturn(false);
        $this->guard($holds, openUploads: false)->assertCanDelete(new DriveContext(self::COMPANY, self::DRIVE, [], 'drive.purge'));
    }

    public function testDriveWithOpenUploadsWaitsForCleanupOutsidePurge(): void
    {
        $holds = $this->createMock(LegalHoldRepository::class);
        $holds->expects(self::once())->method('blocksDeletion')->willReturn(false);
        $this->expectException(NodeDeletionBlockedException::class);
        $this->expectExceptionMessage('upload_cleanup_pending');
        $this->guard($holds, openUploads: true)->assertCanDelete(new DriveContext(self::COMPANY, self::DRIVE, [], 'drive.delete'));
    }

    private function guard(LegalHoldRepository $holds, ?bool $openUploads = null): FlexCrmNodeDeletionGuard
    {
        $db = $this->createMock(DatabaseManager::class);
        if ($openUploads === null) {
            $db->expects(self::never())->method('connection');
        } else {
            $builder = $this->createMock(Builder::class);
            $builder->method('useWritePdo')->willReturnSelf();
            $builder->method('where')->willReturnSelf();
            $builder->method('whereIn')->willReturnSelf();
            $builder->expects(self::once())->method('exists')->willReturn($openUploads);
            $connection = $this->createMock(Connection::class);
            $connection->expects(self::once())->method('table')->with('files.v_upload_sessions')->willReturn($builder);
            $db->expects(self::once())->method('connection')->willReturn($connection);
        }

        return new FlexCrmNodeDeletionGuard($holds, new DrivePurgeUploadGuard(new VaulterDatabase(new DatabaseOptions, $db, new Container)));
    }
}
