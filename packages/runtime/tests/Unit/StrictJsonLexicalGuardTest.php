<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tests;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Runtime\Json\StrictJsonLexicalGuard;
use PHPUnit\Framework\TestCase;

if (is_file(dirname(__DIR__, 4).'/vendor/autoload.php')) {
    require_once dirname(__DIR__, 4).'/vendor/autoload.php';
}

final class StrictJsonLexicalGuardTest extends TestCase
{
    public function testAcceptsValidNestedJsonEscapedUnicodeMonetaryStringsAndEmptyContainers(): void
    {
        $guard = new StrictJsonLexicalGuard();

        $rawJson = '{"title":"Quote \\"Alpha\\" \\u041f\\u0440\\u0438\\u0432\\u0435\\u0442 \\ud83d\\ude80",'
            .'"amount":"1999.95","qty":3,"minor_fee":150,"latitude":55.7558,'
            .'"empty_obj":{},"empty_arr":[],"nested":{"tags":["a","b"],"flags":[true,false,null]}}';

        $guard->assertValidRawJson($rawJson);
        $decoded = $guard->decodeStrict($rawJson);

        self::assertSame('Quote "Alpha" Привет 🚀', $decoded['title']);
        self::assertSame('1999.95', $decoded['amount']);
        self::assertSame(3, $decoded['qty']);
        self::assertSame(150, $decoded['minor_fee']);
        self::assertSame([], $decoded['empty_obj']);
        self::assertSame([], $decoded['empty_arr']);
        self::assertSame(['a', 'b'], $decoded['nested']['tags']);
    }

    public function testRejectsTopLevelDuplicateKeyBeforeJsonDecode(): void
    {
        $guard = new StrictJsonLexicalGuard();

        try {
            $guard->assertValidRawJson('{"a":1,"a":2}');
            self::fail('Expected DomainProblem for top-level duplicate JSON key.');
        } catch (DomainProblem $problem) {
            self::assertSame(400, $problem->httpStatus());
            self::assertSame('protocol.invalid_json_duplicate_key', $problem->errorCode);
            self::assertFalse($problem->isRetryable());
        }
    }

    public function testRejectsFourthLevelNestedDuplicateKeyInsideArrayOfObjects(): void
    {
        $guard = new StrictJsonLexicalGuard();
        $raw = '{"lvl1":{"lvl2":[{"lvl3":{"ok":1}},{"lvl3":{"dup":"first","other":true,"dup":"second"}}]}}';

        try {
            $_ = $guard->decodeStrict($raw);
            self::fail('Expected DomainProblem for nested duplicate key on 4th level.');
        } catch (DomainProblem $problem) {
            self::assertSame(400, $problem->httpStatus());
            self::assertSame('protocol.invalid_json_duplicate_key', $problem->errorCode);
            self::assertFalse($problem->isRetryable());
        }
    }

    public function testRejectsUnicodeEscapeMaskedDuplicateKey(): void
    {
        $guard = new StrictJsonLexicalGuard();

        foreach ([
            '{"a":1,"\u0061":2}',
            '{"🚀":1,"\uD83D\uDE80":2}',
        ] as $payload) {
            try {
                $guard->assertValidRawJson($payload);
                self::fail('Expected DomainProblem for Unicode-masked duplicate key: '.$payload);
            } catch (DomainProblem $problem) {
                self::assertSame(400, $problem->httpStatus());
                self::assertSame('protocol.invalid_json_duplicate_key', $problem->errorCode);
                self::assertFalse($problem->isRetryable());
            }
        }
    }

    public function testRejectsFractionalAndExponentialNumbersInMonetaryFields(): void
    {
        $guard = new StrictJsonLexicalGuard();

        foreach ([
            ['{"amount":10.50}', []],
            ['{"total_price":1e4}', []],
            ['{"subtotal":12.34}', []],
            ['{"unitprice":99.95}', []],
            ['{"nested":{"unitCost":99.01}}', []],
            ['{"amount":[100,25.5]}', []],
            ['{"custom_payout":1E-2}', ['custom_payout']],
        ] as [$payload, $customMonetary]) {
            try {
                /** @var list<string> $customMonetary */
                $guard->assertValidRawJson((string) $payload, $customMonetary);
                self::fail('Expected DomainProblem for monetary float/exponent literal: '.(string) $payload);
            } catch (DomainProblem $problem) {
                self::assertSame(400, $problem->httpStatus());
                self::assertSame('protocol.invalid_monetary_number_literal', $problem->errorCode);
                self::assertFalse($problem->isRetryable());
            }
        }
    }

    public function testRejectsPayloadExceedingMaxBytesAndMaxDepth(): void
    {
        $smallByteGuard = new StrictJsonLexicalGuard(maxBytes: 16, maxDepth: 64);

        try {
            $smallByteGuard->assertValidRawJson('{"message":"this payload is longer than sixteen bytes"}');
            self::fail('Expected 413 DomainProblem when maxBytes is exceeded.');
        } catch (DomainProblem $problem) {
            self::assertSame(413, $problem->httpStatus());
            self::assertSame('protocol.payload_too_large', $problem->errorCode);
            self::assertFalse($problem->isRetryable());
        }

        $shallowGuard = new StrictJsonLexicalGuard(maxBytes: 4096, maxDepth: 3);

        // Inclusive maxDepth = 3 must pass both the lexer and json_decode()
        $atLimit = '{"a":{"b":{"c":1}}}';
        $shallowGuard->assertValidRawJson($atLimit);
        $decodedAtLimit = $shallowGuard->decodeStrict($atLimit);
        self::assertSame(1, $decodedAtLimit['a']['b']['c']);

        try {
            $shallowGuard->assertValidRawJson('{"a":{"b":{"c":{"d":1}}}}');
            self::fail('Expected 400 DomainProblem when maxDepth is exceeded.');
        } catch (DomainProblem $problem) {
            self::assertSame(400, $problem->httpStatus());
            self::assertSame('protocol.invalid_json_max_depth', $problem->errorCode);
            self::assertFalse($problem->isRetryable());
        }

        $depthOneGuard = new StrictJsonLexicalGuard(maxBytes: 4096, maxDepth: 1);
        $depthOneGuard->assertValidRawJson('{"ok":1}');
        self::assertSame(['ok' => 1], $depthOneGuard->decodeStrict('{"ok":1}'));
    }
}
