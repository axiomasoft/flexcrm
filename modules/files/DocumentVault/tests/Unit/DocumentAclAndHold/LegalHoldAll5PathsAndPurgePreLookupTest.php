<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Tests;

use DocumentVault\Infrastructure\Vaulter\FlexCrmNodeDeletionGuard;
use FlexCrm\Modules\DocumentVault\Domain\LegalHold\LegalHoldRepository;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Vaulter\Drive\Contracts\Deletion\DriveContext;
use Vaulter\Drive\Exceptions\Nodes\NodeDeletionBlockedException;

final class LegalHoldAll5PathsAndPurgePreLookupTest extends TestCase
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
            (new FlexCrmNodeDeletionGuard($holds))->assertCanDelete(new DriveContext(self::COMPANY, self::DRIVE, $nodes, $operation));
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
        (new FlexCrmNodeDeletionGuard($holds))->assertCanDelete(new DriveContext(null, self::DRIVE, [], 'drive.purge'));
    }

    public function testUnverifiableTransactionFailsClosed(): void
    {
        $holds = $this->createMock(LegalHoldRepository::class);
        $holds->expects(self::once())->method('blocksDeletion')->willThrowException(new LogicException());
        $this->expectExceptionMessage('legal_hold_custody_unavailable');
        (new FlexCrmNodeDeletionGuard($holds))->assertCanDelete(new DriveContext(self::COMPANY, self::DRIVE, [], 'drive.purge'));
    }

    public function testVerifiedUnheldDriveCanProceed(): void
    {
        $holds = $this->createMock(LegalHoldRepository::class);
        $holds->expects(self::once())->method('blocksDeletion')->willReturn(false);
        (new FlexCrmNodeDeletionGuard($holds))->assertCanDelete(new DriveContext(self::COMPANY, self::DRIVE, [], 'drive.purge'));
    }
}
