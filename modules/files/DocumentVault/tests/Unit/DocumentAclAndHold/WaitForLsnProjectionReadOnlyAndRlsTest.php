<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Tests;

use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories\RedisAclCommitFence;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WaitForLsnProjectionReadOnlyAndRlsTest extends TestCase
{
    /** @return iterable<string, array{mixed, bool}> */
    public static function lsnValues(): iterable
    {
        yield 'zero' => ['0/0', true];
        yield 'maximum' => ['FFFFFFFF/ffffffff', true];
        yield 'mixed case' => ['aB01/10cD', true];
        yield 'too-wide high' => ['000000000/1', false];
        yield 'too-wide low' => ['1/000000000', false];
        yield 'empty low' => ['1/', false];
        yield 'newline' => ["1/2\n", false];
        yield 'injection' => ["1/2'; SELECT 1; --", false];
        yield 'missing' => [null, false];
    }

    #[DataProvider('lsnValues')]
    public function testLsnValidation(mixed $value, bool $valid): void
    {
        self::assertSame($valid, RedisAclCommitFence::valid($value));
    }
}
