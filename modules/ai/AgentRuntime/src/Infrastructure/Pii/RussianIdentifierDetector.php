<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\Pii;

use FlexCrm\Modules\AgentRuntime\Domain\PiiMatch;

final class RussianIdentifierDetector implements \FlexCrm\Modules\AgentRuntime\Application\Ports\PiiTextDetector
{
    /** @return list<PiiMatch> */
    public function detect(#[\SensitiveParameter] string $text): array
    {
        $hits = [];
        $patterns = [
            'PASSPORT' => '/(?:паспорт(?:а|у|ом)?|серия\s+и\s+номер)[\s№:]*([0-9]{2}[ -]?[0-9]{2}[ -]?[0-9]{6})(?![0-9])/iu',
            'EMAIL' => "/([A-Z0-9.!#\x24%&'*+\/=?^_`{|}~-]+@[A-Z0-9-]+(?:\.[A-Z0-9-]+)+)/i",
            'SNILS' => '/(?<![0-9])([0-9]{3}[ -][0-9]{3}[ -][0-9]{3}[ -][0-9]{2})(?![0-9])/',
            'PHONE' => '/(?<![0-9])((?:\+7|8)[ .-]?\(?[3489][0-9]{2}\)?[ .-]?[0-9]{3}[ .-]?[0-9]{2}[ .-]?[0-9]{2})(?![0-9])/',
            'CARD' => '/(?<![0-9])([0-9]{4}[ -][0-9]{4}[ -][0-9]{4}[ -][0-9]{4,7})(?![0-9])/',
            'NUMERIC' => '/(?<![0-9])([0-9]{10,20})(?![0-9])/',
        ];
        foreach ($patterns as $kind => $pattern) {
            preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE);
            foreach ($matches[1] as [$raw, $offset]) {
                $digits = preg_replace('/[^0-9]/', '', $raw) ?? '';
                $category = match ($kind) {
                    'SNILS' => $this->snils($digits) ? $kind : null,
                    'CARD' => $this->luhn($digits) ? $kind : null,
                    'NUMERIC' => $this->classify($digits),
                    default => $kind,
                };
                if ($category !== null) {
                    $hits[] = new PiiMatch($offset, strlen($raw), $category, $raw);
                }
            }
        }

        return $hits;
    }

    private function classify(string $digits): ?string
    {
        return match (true) {
            strlen($digits) === 12 && $this->inn($digits) => 'INN_FL',
            strlen($digits) === 11 && $this->snils($digits) => 'SNILS',
            strlen($digits) === 20 && in_array(substr($digits, 0, 5), ['40817', '40820', '42301'], true) => 'BANK_ACC_FL',
            strlen($digits) >= 13 && strlen($digits) <= 19 && $this->luhn($digits) => 'CARD',
            default => null,
        };
    }

    private function inn(string $digits): bool
    {
        return $this->weighted($digits, [7, 2, 4, 10, 3, 5, 9, 4, 6, 8]) % 11 % 10 === (int) $digits[10]
            && $this->weighted($digits, [3, 7, 2, 4, 10, 3, 5, 9, 4, 6, 8]) % 11 % 10 === (int) $digits[11];
    }

    private function snils(string $digits): bool
    {
        $checksum = $this->weighted($digits, range(9, 1)) % 101;

        return (int) substr($digits, 0, 9) > 1001998
            && ($checksum === 100 ? 0 : $checksum) === (int) substr($digits, 9);
    }

    private function weighted(string $digits, array $weights): int
    {
        $sum = 0;
        foreach ($weights as $index => $weight) {
            $sum += (int) $digits[$index] * $weight;
        }

        return $sum;
    }

    private function luhn(string $digits): bool
    {
        if (preg_match('/\A([0-9])\1+\z/', $digits) === 1) {
            return false;
        }
        $sum = 0;
        for ($i = strlen($digits) - 1, $double = false; $i >= 0; $i--, $double = !$double) {
            $value = (int) $digits[$i] * ($double ? 2 : 1);
            $sum += $value > 9 ? $value - 9 : $value;
        }

        return $sum % 10 === 0;
    }
}
