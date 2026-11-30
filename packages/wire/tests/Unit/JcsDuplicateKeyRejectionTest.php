<?php

declare(strict_types=1);

namespace FlexChassis\Wire\Tests\Unit;

use FlexChassis\Wire\Jcs\DuplicateJsonKeyException;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Jcs\JcsDigest;
use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class JcsDuplicateKeyRejectionTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function duplicates(): iterable
    {
        yield 'amount' => ['{"amount":1,"amount":999}'];
        yield 'nested in array' => ['{"a":[{"b":{"c":0,"c":4}}]}'];
        yield 'escaped equivalent' => ['{"a":null,"\\u0061":2}'];
        yield 'surrogate pair equivalent' => ['{"😀":null,"\\uD83D\\uDE00":2}'];
        yield 'numeric keys' => ['{"0":0,"\\u0030":1}'];
        yield 'NUL prefix' => ['{"\\u0000x":0,"\\u0000x":1}'];
    }

    #[DataProvider('duplicates')]
    public function testDuplicateMembersAtAnyDepthAreRejected(string $input): void
    {
        $this->expectException(DuplicateJsonKeyException::class);
        $this->expectExceptionCode(400);
        (new JcsCanonicalizer())->canonicalize($input);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidJson(): iterable
    {
        yield 'lone high surrogate' => ['"\\uD800"'];
        yield 'lone low surrogate in key' => ['{"\\uDC00":null}'];
        yield 'high surrogate followed by BMP' => ['"\\uD800\\u0000"'];
        yield 'raw UTF-8 surrogate' => ["\"\xED\xA0\x80\""];
        yield 'malformed UTF-8' => ["\"\xFF\""];
        yield 'raw control' => ["\"\n\""];
        yield 'unknown escape' => ['"\\q"'];
        yield 'NaN' => ['NaN'];
        yield 'infinity' => ['Infinity'];
        yield 'negative infinity' => ['-Infinity'];
        yield 'overflow' => ['[-1e1000]'];
        yield 'leading zero' => ['01'];
        yield 'empty fraction' => ['1.'];
        yield 'trailing data' => ['{"a":1} null'];
        yield 'trailing array comma' => ['[1,]'];
        yield 'trailing object comma' => ['{"a":1,}'];
        yield 'nesting' => [str_repeat('[', 513).'0'.str_repeat(']', 513)];
    }

    #[DataProvider('invalidJson')]
    public function testInvalidJsonIsRejected(string $json): void
    {
        $this->expectException(JsonException::class);
        (new JcsCanonicalizer())->canonicalize($json);
    }

    public function testUtf16OrderStringsAndDigest(): void
    {
        $canonicalizer = new JcsCanonicalizer();
        $input = '{"\\ufb33":"Hebrew","😀":"Emoji","€":"Euro","ö":"Latin","1":"One","\\r":"CR","\\u0080":"C1",'
            .'"nested":[{"b":1,"a":2},{"0":{}},[]],"\\u0000x":"\\u0000\\b\\f\\t\\n\\r\\u001f\\/\\u2028"}';
        $expected = '{"\\u0000x":"\\u0000\\b\\f\\t\\n\\r\\u001f/'.mb_chr(0x2028, 'UTF-8').'",'
            .'"\\r":"CR","1":"One","nested":[{"a":2,"b":1},{"0":{}},[]],"'.mb_chr(0x80, 'UTF-8').'":"C1",'
            .'"ö":"Latin","€":"Euro","😀":"Emoji","דּ":"Hebrew"}';
        self::assertSame($expected, $canonicalizer->canonicalize($input));
        self::assertSame('jcs-sha256-v1:'.hash('sha256', $expected), JcsDigest::ofCanonical($expected)->value);
        self::assertSame('[{"0":0,"01":1},{"é":1},{"é":2}]', $canonicalizer->canonicalize('[{"01":1,"0":-0},{"é":1},{"é":2}]'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function appendixB(): iterable
    {
        // RFC 8785 Appendix B, Table 1 (finite binary64 samples).
        $numbers = [
            'x0000000000000000' => '0',
            'x8000000000000000' => '0',
            'x0000000000000001' => '5e-324',
            'x8000000000000001' => '-5e-324',
            'x7fefffffffffffff' => '1.7976931348623157e+308',
            'xffefffffffffffff' => '-1.7976931348623157e+308',
            'x4340000000000000' => '9007199254740992',
            'xc340000000000000' => '-9007199254740992',
            'x4430000000000000' => '295147905179352830000',
            'x44b52d02c7e14af5' => '9.999999999999997e+22',
            'x44b52d02c7e14af6' => '1e+23',
            'x44b52d02c7e14af7' => '1.0000000000000001e+23',
            'x444b1ae4d6e2ef4e' => '999999999999999700000',
            'x444b1ae4d6e2ef4f' => '999999999999999900000',
            'x444b1ae4d6e2ef50' => '1e+21',
            'x3eb0c6f7a0b5ed8c' => '9.999999999999997e-7',
            'x3eb0c6f7a0b5ed8d' => '0.000001',
            'x41b3de4355555553' => '333333333.3333332',
            'x41b3de4355555554' => '333333333.33333325',
            'x41b3de4355555555' => '333333333.3333333',
            'x41b3de4355555556' => '333333333.3333334',
            'x41b3de4355555557' => '333333333.33333343',
            'xbecbf647612f3696' => '-0.0000033333333333333333',
            'x43143ff3c1cb0959' => '1424953923781206.2',
        ];

        foreach ($numbers as $hex => $canonical) {
            yield substr($hex, 1) => [substr($hex, 1), $canonical];
        }
    }

    #[DataProvider('appendixB')]
    public function testAppendixBGoldenVectors(string $hex, string $expected): void
    {
        $binary = hex2bin($hex);
        self::assertIsString($binary);
        $decoded = unpack('Enumber', $binary);
        self::assertIsArray($decoded);
        $value = $decoded['number'];
        self::assertIsFloat($value);
        self::assertSame($expected, (new JcsCanonicalizer())->canonicalize(sprintf('%.17H', $value)));
    }

    public function testShortestSerializationIsIndependentOfIniPrecision(): void
    {
        $previous = ini_set('serialize_precision', '3');
        self::assertIsString($previous);
        try {
            self::assertSame('[0,1e+23,0.000001,333333333.3333333]', (new JcsCanonicalizer())->canonicalize('[-0.0,1e23,1e-6,333333333.33333329]'));
            self::assertSame('3', ini_get('serialize_precision'));
        } finally {
            ini_set('serialize_precision', $previous);
        }
    }

    public function testWireNumbersAreExactSafeIntegers(): void
    {
        $jcs = new JcsCanonicalizer();
        self::assertSame('{"amount":"1.00","count":9007199254740991}', $jcs->canonicalize('{"count":9007199254740991,"amount":"1.00"}', true));

        foreach (['1.0', '0.01', '1e2', '-0.0', '9007199254740992', '-9007199254740993'] as $literal) {
            try {
                $jcs->canonicalize($literal, true);
                self::fail('Wire accepted a non-safe-integer number.');
            } catch (JsonException $error) {
                self::assertStringContainsString('safe integers', $error->getMessage());
            }
        }
    }
}
