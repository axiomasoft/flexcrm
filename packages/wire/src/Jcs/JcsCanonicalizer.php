<?php

declare(strict_types=1);

namespace FlexChassis\Wire\Jcs;

use JsonException;

final class JcsCanonicalizer
{
    private const int JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
        | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS;

    public function canonicalize(string $json, bool $zeroFloat = false): string
    {
        return $this->serialize(StreamingJsonLexer::scan($json, $zeroFloat));
    }

    private function serialize(mixed $value): string
    {
        if ($value instanceof JsonObject) {
            $sortKeys = [];
            foreach ($value->members as $key => $_) {
                $sortKeys[$key] = mb_convert_encoding((string) $key, 'UTF-16BE', 'UTF-8');
            }
            uasort($sortKeys, strcmp(...));

            $members = [];
            foreach ($sortKeys as $key => $_) {
                $members[] = json_encode((string) $key, self::JSON_FLAGS).':'.$this->serialize($value->members[$key]);
            }

            return '{'.implode(',', $members).'}';
        }
        if (is_array($value)) {
            return '['.implode(',', array_map($this->serialize(...), $value)).']';
        }

        return is_float($value) ? $this->number($value) : json_encode($value, self::JSON_FLAGS);
    }

    private function number(float $value): string
    {
        if ($value == 0.0) {
            return '0';
        }

        // Zend's shortest round-trip binary64 formatter supplies the significant digits.
        $precision = ini_get('serialize_precision');
        if ($precision !== '-1' && ini_set('serialize_precision', '-1') === false) {
            throw new JsonException('Shortest JSON number formatting is unavailable.');
        }
        try {
            $shortest = json_encode($value, self::JSON_FLAGS);
        } finally {
            if ($precision !== '-1' && $precision !== false) {
                ini_set('serialize_precision', $precision);
            }
        }

        if (!str_contains($shortest, 'e')) {
            return $shortest;
        }

        [$mantissa, $exponent] = explode('e', $shortest);
        $mantissa = str_ends_with($mantissa, '.0') ? substr($mantissa, 0, -2) : $mantissa;
        $power = (int) $exponent;

        // ECMAScript uses fixed notation for magnitudes in [1e-6, 1e21).
        if ($power < -6 || $power >= 21) {
            return $mantissa.'e'.($power < 0 ? '' : '+').$power;
        }
        $sign = str_starts_with($mantissa, '-') ? '-' : '';
        $digits = str_replace('.', '', ltrim($mantissa, '-'));
        $point = $power + 1;
        if ($point <= 0) {
            return $sign.'0.'.str_repeat('0', -$point).$digits;
        }
        if ($point >= strlen($digits)) {
            return $sign.str_pad($digits, $point, '0');
        }

        return $sign.substr($digits, 0, $point).'.'.substr($digits, $point);
    }
}
