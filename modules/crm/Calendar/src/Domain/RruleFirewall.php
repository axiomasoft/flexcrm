<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Domain;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use DateTimeImmutable;
use DateTimeZone;

final class RruleFirewall
{
    public const int MAX_CANDIDATE_STEPS = 5000;
    public const int MAX_INSTANCES = 1000;

    private const array PARTS = [
        'FREQ', 'INTERVAL', 'COUNT', 'UNTIL', 'WKST', 'BYSECOND', 'BYMINUTE', 'BYHOUR',
        'BYDAY', 'BYMONTHDAY', 'BYYEARDAY', 'BYWEEKNO', 'BYMONTH', 'BYSETPOS',
    ];

    /** @return array<string,string> */
    public function parse(string $text): array
    {
        if (strlen($text) > 4096 || !preg_match('/\A[A-Z0-9=;,+:-]+\z/', $text = strtoupper($text))) {
            throw self::invalid();
        }
        $parts = [];
        foreach (explode(';', str_starts_with($text, 'RRULE:') ? substr($text, 6) : $text) as $component) {
            [$key, $value] = array_pad(explode('=', $component, 2), 2, '');
            if (isset($parts[$key]) || !in_array($key, self::PARTS, true) || $value === '') {
                throw self::invalid();
            }
            $parts[$key] = $value;
            if (str_starts_with($key, 'BY') && substr_count($value, ',') >= 64) {
                throw self::invalid();
            }
        }

        if (!in_array($parts['FREQ'] ?? '', ['DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'], true)
            || !$this->bounded($parts['INTERVAL'] ?? '1', 1000)
            || !$this->bounded($parts['COUNT'] ?? '1', 10000)
            || (isset($parts['COUNT']) && isset($parts['UNTIL']))) {
            throw self::invalid();
        }

        $clockCombinations = 1;
        foreach (['BYHOUR', 'BYMINUTE', 'BYSECOND'] as $clockPart) {
            $clockCombinations *= 1 + substr_count($parts[$clockPart] ?? '', ',');
        }
        $daysPerPeriod = match ($parts['FREQ']) {
            'WEEKLY' => 7,
            'MONTHLY' => 31,
            'YEARLY' => 366,
            default => 1,
        };
        if ($clockCombinations * $daysPerPeriod > self::MAX_CANDIDATE_STEPS) {
            throw self::invalid();
        }
        if (isset($parts['UNTIL'])) {
            $this->until($parts['UNTIL']);
        }

        return $parts;
    }

    public function until(string $value): DateTimeImmutable
    {
        $format = match (true) {
            preg_match('/\A[0-9]{8}T[0-9]{6}Z\z/', $value) === 1 => 'Ymd\THis\Z',
            preg_match('/\A[0-9]{8}T[0-9]{6}\z/', $value) === 1 => 'Ymd\THis',
            preg_match('/\A[0-9]{8}\z/', $value) === 1 => 'Ymd',
            default => throw self::invalid(),
        };
        $date = DateTimeImmutable::createFromFormat('!'.$format, $value, new DateTimeZone('UTC'));
        if (!$date || $date->format($format) !== $value) {
            throw self::invalid();
        }

        return $date;
    }

    public static function invalid(): DomainProblem
    {
        return CalendarProblems::fromCode('cal.rrule.dos_or_invalid', 422, 'Invalid or excessive recurrence rule.');
    }

    private function bounded(string $value, int $max): bool
    {
        return ctype_digit($value) && (int) $value >= 1 && (int) $value <= $max;
    }
}
