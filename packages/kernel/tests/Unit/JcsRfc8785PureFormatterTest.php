<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\Tests\Unit;

use FlexChassis\Kernel\Json\DuplicateJsonKeyException;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Json\JcsDigest;
use JsonException;
use PHPUnit\Framework\TestCase;

final class JcsRfc8785PureFormatterTest extends TestCase
{
    public function test_rfc8785_appendix_b_vectors_and_utf16be_sorting_without_mutating_serialize_precision(): void
    {
        $originalPrecision = ini_get('serialize_precision');
        ini_set('serialize_precision', '14');

        try {
            $jcs = new JcsCanonicalizer();

            // RFC 8785 Appendix B & ECMA-262 §6.1.6.1.20 exact binary64 vectors
            $numberVectors = [
                '0' => 0.0,
                '-0.0' => -0.0,
                '1e-6' => 1e-6,
                '1e-7' => 1e-7,
                '1e20' => 1e20,
                '1e21' => 1e21,
                '5e-324' => 5e-324,
                '0.3' => 0.3,
                '333333333.33333329' => 333333333.33333329,
                '1e30' => 1e30,
                '4.50' => 4.50,
                '2e-3' => 2e-3,
                '0.000000000000000000000000001' => 1e-27,
                '1.7976931348623157e+308' => PHP_FLOAT_MAX,
                '9007199254740991' => 9007199254740991.0,
                '9007199254740992' => 9007199254740992.0,
                '-9007199254740991' => -9007199254740991.0,
                '100000000000000000000' => 100000000000000000000.0,
            ];

            $expected = [
                '0' => '0',
                '-0.0' => '0',
                '1e-6' => '0.000001',
                '1e-7' => '1e-7',
                '1e20' => '100000000000000000000',
                '1e21' => '1e+21',
                '5e-324' => '5e-324',
                '0.3' => '0.3',
                '333333333.33333329' => '333333333.3333333',
                '1e30' => '1e+30',
                '4.50' => '4.5',
                '2e-3' => '0.002',
                '0.000000000000000000000000001' => '1e-27',
                '1.7976931348623157e+308' => '1.7976931348623157e+308',
                '9007199254740991' => '9007199254740991',
                '9007199254740992' => '9007199254740992',
                '-9007199254740991' => '-9007199254740991',
                '100000000000000000000' => '100000000000000000000',
            ];

            foreach ($numberVectors as $label => $floatVal) {
                $this->assertSame(
                    $expected[$label],
                    JcsCanonicalizer::formatEcmaNumber($floatVal),
                    "Mismatch for vector {$label}",
                );
            }

            // RFC 8785 §3.2.2.3 document vector
            $rfcNumbersJson = '{"numbers":[333333333.33333329,1E30,4.50,2e-3,0.000000000000000000000000001,-0.0,1e-6,1e-7,1e20,1e21,5e-324,0.3]}';
            $this->assertSame(
                '{"numbers":[333333333.3333333,1e+30,4.5,0.002,1e-27,0,0.000001,1e-7,100000000000000000000,1e+21,5e-324,0.3]}',
                $jcs->canonicalize($rfcNumbersJson),
            );

            // RFC 8785 §3.2.3 UTF-16BE key sorting including surrogate pairs (U+1F600 must sort BEFORE U+FB33)
            $sortingJson = '{"\u20ac":"Euro Sign","\r":"Carriage Return","1":"One","\u0080":"Control","\ufb33":"Hebrew Letter Dalet With Dagesh","\ud83d\ude00":"Emoji: Grinning Face","ö":"Latin Small Letter O With Diaeresis"}';
            $canonicalSorted = $jcs->canonicalize($sortingJson);
            $this->assertSame(
                '{"\r":"Carriage Return","1":"One","'."\u{0080}".'":"Control","ö":"Latin Small Letter O With Diaeresis","€":"Euro Sign","😀":"Emoji: Grinning Face","דּ":"Hebrew Letter Dalet With Dagesh"}',
                $canonicalSorted,
            );

            // RFC 8785 §3.2.2.2 control char escaping (0x00..0x1F lowercase hex, unescaped /)
            $this->assertSame('{"c":"\u0000\b\t\n\u000b\f\r/"}', $jcs->canonicalize('{"c":"\u0000\b\t\n\u000B\f\r\/"}'));

            // Verify zero INI mutation occurred during canonicalization
            $this->assertSame('14', ini_get('serialize_precision'));

            // Digest helper round-trip
            $digest = JcsDigest::ofCanonical($canonicalSorted);
            $this->assertTrue($digest->equals(new JcsDigest(JcsDigest::PREFIX.hash('sha256', $canonicalSorted))));
        } finally {
            if ($originalPrecision !== false) {
                ini_set('serialize_precision', $originalPrecision);
            }
        }
    }

    public function test_canonicalize_value_with_zero_float_rejects_floats_and_accepts_safe_integers(): void
    {
        $jcs = new JcsCanonicalizer();

        $this->assertSame('{"a":1,"b":[2,3]}', $jcs->canonicalizeValue(['b' => [2, 3], 'a' => 1], zeroFloat: true));

        $this->expectException(JsonException::class);
        $jcs->canonicalizeValue(['amount' => 1.0], zeroFloat: true);
    }

    public function test_nan_and_infinity_are_rejected_with_json_exception(): void
    {
        foreach ([NAN, INF, -INF] as $nonFinite) {
            try {
                JcsCanonicalizer::formatEcmaNumber($nonFinite);
                $this->fail('Expected JsonException for non-finite IEEE-754 value.');
            } catch (JsonException) {
                $this->addToAssertionCount(1);
            }
        }

        $jcs = new JcsCanonicalizer();
        $this->expectException(JsonException::class);
        $jcs->canonicalizeValue(['bad' => INF]);
    }

    public function test_duplicate_object_keys_throw_duplicate_json_key_exception(): void
    {
        $jcs = new JcsCanonicalizer();

        $this->expectException(DuplicateJsonKeyException::class);
        $jcs->canonicalize('{"a":1,"a":2}');
    }
}
