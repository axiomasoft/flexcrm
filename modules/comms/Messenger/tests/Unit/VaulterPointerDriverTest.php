<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Tests\Unit;

use Chatom\Storage\Exceptions\StorageDriverUnavailableException;
use FlexCrm\Modules\Messenger\Domain\VaulterPointer;
use FlexCrm\Modules\Messenger\Infrastructure\Chatom\VaulterPointerDriver;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VaulterPointerDriverTest extends TestCase
{
    public function testRawUploadCannotBypassTheCustodyPipeline(): void
    {
        $file = new UploadedFile(__FILE__, 'example.txt', 'text/plain', test: true);
        $this->expectException(StorageDriverUnavailableException::class);
        (new VaulterPointerDriver)->store($file, 'attachments');
    }

    #[DataProvider('malformedLocators')]
    public function testRejectsNonPointerLocators(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new VaulterPointerDriver)->delete($value);
    }

    public static function malformedLocators(): iterable
    {
        yield 'binary' => ["\0\xff"];
        yield 'signed URL' => ['https://s3.invalid/path?X-Amz-Signature=deadbeef'];
        yield 'path injection' => ['vaulter:a:b:../../c'];
    }

    public function testPointerDerivesAKeyWithinTheTenantCas(): void
    {
        $digest = str_repeat('ab', 32);
        $locator = 'vaulter:00000000-0000-7000-8000-000000000001:00000000-0000-7000-8000-000000000002:'.$digest;
        $pointer = VaulterPointer::parse($locator);
        self::assertSame($locator, $pointer->value());
        self::assertSame('cas/00000000000070008000000000000003/ab/'.$digest, $pointer->objectKey('00000000-0000-7000-8000-000000000003'));
    }
}
