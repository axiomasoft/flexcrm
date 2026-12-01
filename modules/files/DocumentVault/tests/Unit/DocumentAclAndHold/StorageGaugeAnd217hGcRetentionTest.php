<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Tests;

use Brick\Math\BigInteger;
use FlexCrm\Modules\DocumentVault\Domain\Custody\BlobRetention;
use FlexCrm\Modules\DocumentVault\Domain\StorageGauge\StorageGauge;
use FlexCrm\Modules\DocumentVault\Domain\Upload\UploadRefusal;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StorageGaugeAnd217hGcRetentionTest extends TestCase
{
    public function testHeldBytesAndReservationsAreAccountedForSeparately(): void
    {
        $gauge = new StorageGauge(BigInteger::of(1_073_741_802), BigInteger::of('99999999999999999999999'));
        $gauge->assertFits(20, '1', '2');
        self::assertSame([
            'storage.active_bytes' => '1073741802',
            'storage.legal_hold_bytes' => '99999999999999999999999',
        ], $gauge->series());
    }

    public function testActiveBytesAndOpenReservationsPermitNoOverage(): void
    {
        $gauge = new StorageGauge(BigInteger::of(1_073_741_802), BigInteger::zero());
        try {
            $gauge->assertFits(21, '1', '2');
            self::fail('Upload exceeded its active storage limit.');
        } catch (UploadRefusal $refusal) {
            self::assertSame(402, $refusal->status);
            self::assertSame('quota_exceeded', $refusal->problem);
        }
    }

    public function testTooLargeUploadIsRejectedEvenWithAnUnlimitedTariff(): void
    {
        $this->expectExceptionMessage('upload_too_large');
        (new StorageGauge(BigInteger::zero(), BigInteger::zero()))->assertFits(5_368_709_121, null);
    }

    public function testFractionalGiBIsComparedWithoutRounding(): void
    {
        $gauge = new StorageGauge(BigInteger::zero(), BigInteger::zero());
        $gauge->assertFits(1, '0.000000001');
        $this->expectExceptionMessage('quota_exceeded');
        $gauge->assertFits(2, '0.000000001');
    }

    public function test217HoursIsAccepted(): void
    {
        self::assertSame(217, (new BlobRetention(217, 217))->graceHours);
    }

    /** @return iterable<array{int, int}> */
    public static function unsafeGraceHours(): iterable
    {
        yield [216, 217];
        yield [217, 216];
    }

    #[DataProvider('unsafeGraceHours')]
    public function testEachGcRetentionWindowMustExceed216Hours(int $grace, int $orphan): void
    {
        $this->expectException(InvalidArgumentException::class);
        new BlobRetention($grace, $orphan);
    }
}
