<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Tests;

use FlexCrm\Modules\DocumentVault\Tests\FilesTestScope;
use FlexCrm\Modules\OfficeCollab\Application\Revocation\Services\FourVectorPermissionVersionService;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\ControlPublisher;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\FourVector;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\PermissionChanged;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\PermissionScope;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\PermissionVersionsRepository;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\StalePermissionVersion;
use Illuminate\Database\Connection;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FourVectorPermissionFenceTest extends TestCase
{
    #[DataProvider('versions')]
    public function testEachCoordinateIsFenced(array $claim, bool $current): void
    {
        $drive = '0194f3a0-0005-7000-8000-000000000011';
        $node = '0194f3a0-0005-7000-8000-000000000012';
        $company = FilesTestScope::COMPANY;
        $subject = FilesTestScope::ACTOR;
        $db = $this->createStub(Connection::class);
        $repository = $this->createMock(PermissionVersionsRepository::class);
        $repository->expects($this->once())->method('lockForWrite')->with($db, $company, [
            PermissionScope::forVector('global'), PermissionScope::forVector('drive', $drive),
            PermissionScope::forVector('node', $node), PermissionScope::forVector('subject', $subject, 'org_user'),
        ]);
        $repository->expects($this->once())->method('current')->willReturn(new FourVector(4, 3, 2, 1));
        $control = $this->createMock(ControlPublisher::class);
        $control->expects($this->never())->method('publish');
        $service = new FourVectorPermissionVersionService($repository, $control);
        if (!$current) {
            $this->expectException(StalePermissionVersion::class);
            $this->expectExceptionMessage('STALE_PERMISSION_VERSION');
        }

        $service->assertCurrent($db, $company, $drive, $node, $subject, 'org_user', FourVector::fromClaim($claim));
    }

    public static function versions(): array
    {
        return [
            'current' => [['drive' => 4, 'node' => 3, 'subject' => 2, 'global' => 1], true],
            'drive change' => [['drive' => 3, 'node' => 3, 'subject' => 2, 'global' => 1], false],
            'node change' => [['drive' => 4, 'node' => 2, 'subject' => 2, 'global' => 1], false],
            'role change' => [['drive' => 4, 'node' => 3, 'subject' => 1, 'global' => 1], false],
            'tariff change' => [['drive' => 4, 'node' => 3, 'subject' => 2, 'global' => 0], false],
            'future subject' => [['drive' => 4, 'node' => 3, 'subject' => 3, 'global' => 1], false],
        ];
    }

    public function testLegacyTwoVectorIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        FourVector::fromClaim(['drive' => 4, 'global' => 1]);
    }

    public function testPersistedBumpPublishesOnlyFromCommitCallback(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('transactionLevel')->willReturn(1);
        $db->expects($this->once())->method('afterCommit')->willReturnCallback(static function (callable $work) use (&$afterCommit): void {
            $afterCommit = $work;
        });
        $scope = PermissionScope::forVector('subject', FilesTestScope::ACTOR, 'org_user');
        $change = new PermissionChanged(FilesTestScope::COMPANY, $scope, 1);
        $versions = $this->createMock(PermissionVersionsRepository::class);
        $versions->expects($this->once())->method('bump')->with($db, $change->company, $scope)->willReturn($change);
        $control = $this->createMock(ControlPublisher::class);
        $committed = false;
        $control->expects($this->once())->method('publish')->with($change)->willReturnCallback(function () use (&$committed): void {
            self::assertTrue($committed);
        });

        $service = new FourVectorPermissionVersionService($versions, $control);
        self::assertSame($change, $service->bump($db, $change->company, $scope));
        $committed = true;
        $afterCommit();
    }
}
