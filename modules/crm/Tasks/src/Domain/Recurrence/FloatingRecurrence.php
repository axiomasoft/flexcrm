<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Recurrence;

use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;

final readonly class FloatingRecurrence
{
    /** @var array<string, string> */
    public array $parts;
    public DateTimeZone $zone;
    public DateTimeImmutable $anchor;
    public ?DateTimeImmutable $until;
    public string $wallTime;

    public function __construct(
        public string $rrule,
        string $zone,
        string $wallTime,
        string $anchor,
        ?string $until,
    ) {
        if (!in_array($zone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)
            || !preg_match('/\A(?:[01][0-9]|2[0-3]):[0-5][0-9](?::[0-5][0-9])?\z/', $wallTime)) {
            throw self::invalid();
        }
        $this->zone = new DateTimeZone($zone);
        $this->wallTime = strlen($wallTime) === 5 ? $wallTime.':00' : $wallTime;
        $this->anchor = self::date($anchor);
        $end = $until === null ? null : self::date($until);
        if ($end !== null && $end < $this->anchor) {
            throw self::invalid();
        }

        [$this->parts, $ruleEnd] = $this->parse($rrule);
        $this->until = $end === null ? $ruleEnd : ($ruleEnd === null ? $end : min($end, $ruleEnd));
    }

    /** @return array{array<string, string>, ?DateTimeImmutable} */
    private function parse(string $value): array
    {
        if (strlen($value) > 2048 || str_contains(strtoupper($value), 'TZID')) {
            throw self::invalid();
        }
        $lines = preg_split('/\r?\n/', strtoupper(trim($value)));
        if ($lines === false || count($lines) > 2) {
            throw self::invalid();
        }
        if (count($lines) === 2) {
            $start = array_shift($lines);
            if (!preg_match('/\ADTSTART(?:;VALUE=DATE)?:([0-9]{8}(?:T[0-9]{6})?)\z/', $start, $match)
                || !in_array($match[1], [$this->anchor->format('Ymd'),
                    $this->anchor->format('Ymd').'T'.str_replace(':', '', $this->wallTime)], true)) {
                throw self::invalid();
            }
        }
        $rrule = $lines[0];
        $parts = [];
        foreach (explode(';', str_starts_with($rrule, 'RRULE:') ? substr($rrule, 6) : $rrule) as $part) {
            if (!preg_match('/\A([A-Z]+)=([A-Z0-9,+-]+)\z/', $part, $match) || isset($parts[$match[1]])) {
                throw self::invalid();
            }
            $parts[$match[1]] = $match[2];
        }
        if (!in_array($parts['FREQ'] ?? null, ['DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'], true)
            || array_intersect_key($parts, array_flip(['DTSTART', 'BYHOUR', 'BYMINUTE', 'BYSECOND'])) !== []) {
            throw self::invalid();
        }
        $until = isset($parts['UNTIL']) ? $this->ruleEnd($parts['UNTIL']) : null;
        if ($until !== null && (isset($parts['COUNT']) || $until < $this->anchor)) {
            throw self::invalid();
        }
        unset($parts['UNTIL']);

        return [$parts, $until];
    }

    private function ruleEnd(string $until): DateTimeImmutable
    {
        if (!preg_match('/\A([0-9]{4})([0-9]{2})([0-9]{2})(?:T((?:[01][0-9]|2[0-3])[0-5][0-9][0-5][0-9]))?\z/', $until, $match)) {
            throw self::invalid();
        }
        $end = self::date("$match[1]-$match[2]-$match[3]");
        if (isset($match[4]) && strcmp($match[4], str_replace(':', '', $this->wallTime)) < 0) {
            return $end->modify('-1 day');
        }

        return $end;
    }

    public static function date(string $value): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d') !== $value || str_starts_with($value, '0000-')) {
            throw self::invalid();
        }

        return $date;
    }

    public static function invalid(): TaskRuleViolation
    {
        return TaskRuleViolation::invalidInput('Specify a floating date-based RRULE, an IANA zone and a valid local wall time.', 'tsk_recurrence_rule_invalid');
    }
}
