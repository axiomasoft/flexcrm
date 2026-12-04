<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Recurrence;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use InvalidArgumentException;
use RRule\RRule;

/**
 * Evaluates RFC 5545 `RRULE` schedules using `rlanvin/php-rrule ^3.0`
 * anchored in the creator's local `creator_timezone` and projected to UTC.
 */
final readonly class RlanvinRruleEvaluator
{
    public function assertValidRrule(string $rrule, string $creatorTimezone): DateTimeZone
    {
        $trimmed = trim($rrule);
        if ($trimmed === '' || strlen($trimmed) > 2048 || preg_match('/(?:Z|TZID)/i', $trimmed) === 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.invalid_rrule',
                detail: 'RRULE must be a valid RFC 5545 floating rule (1..2048 chars, without embedded Z or TZID).',
            );
        }

        $tz = $this->parseTimezone($creatorTimezone);
        $this->buildRRule($trimmed, new DateTimeImmutable('2026-01-01 09:00:00', $tz));

        return $tz;
    }

    /**
     * Computes the next occurrence UTC timestamp at or after `$notBeforeUtc`,
     * evaluating local wall-clock time (`$anchorLocalDate $wallTime`) in `$creatorTimezone`.
     */
    #[\NoDiscard]
    public function nextOccurrenceUtc(
        string $rrule,
        string $creatorTimezone,
        string $anchorLocalDate,
        string $wallTime,
        DateTimeImmutable $notBeforeUtc,
        ?string $untilLocalDate = null,
    ): ?DateTimeImmutable {
        $tz = $this->assertValidRrule($rrule, $creatorTimezone);
        $dtStart = $this->parseLocalDateTime($anchorLocalDate, $wallTime, $tz);
        $untilLocal = $untilLocalDate !== null
            ? $this->parseLocalDateTime($untilLocalDate, '23:59:59', $tz)
            : null;

        $rule = $this->buildRRule($rrule, $dtStart, $untilLocal);
        $notBeforeLocal = $notBeforeUtc->setTimezone($tz);

        $occurrences = $rule->getOccurrencesAfter($notBeforeLocal, inclusive: true, limit: 1);
        if ($occurrences === []) {
            return null;
        }

        $nextLocal = DateTimeImmutable::createFromInterface($occurrences[0]);
        if ($untilLocal !== null && $nextLocal > $untilLocal) {
            return null;
        }

        return $nextLocal->setTimezone(new DateTimeZone('UTC'));
    }

    private function parseTimezone(string $creatorTimezone): DateTimeZone
    {
        $trimmed = trim($creatorTimezone);
        if ($trimmed === '') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.invalid_timezone',
                detail: 'creator_timezone must not be empty.',
            );
        }

        try {
            return new DateTimeZone($trimmed);
        } catch (Exception) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.invalid_timezone',
                detail: sprintf('Invalid IANA creator_timezone "%s".', $creatorTimezone),
            );
        }
    }

    private function parseLocalDateTime(string $localDate, string $wallTime, DateTimeZone $tz): DateTimeImmutable
    {
        if (preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $localDate) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.invalid_recurrence_anchor',
                detail: 'anchor_local_date must be formatted as YYYY-MM-DD.',
            );
        }

        $normalizedTime = preg_match('/\A[0-9]{2}:[0-9]{2}\z/', $wallTime) === 1
            ? $wallTime.':00'
            : $wallTime;

        if (preg_match('/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]\z/', $normalizedTime) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.invalid_wall_time',
                detail: 'wall_time must be formatted as HH:MM or HH:MM:SS (< 24:00).',
            );
        }

        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $localDate.' '.$normalizedTime, $tz);
        if ($parsed === false) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.invalid_recurrence_anchor',
                detail: 'Unable to parse recurrence anchor date/time.',
            );
        }

        return $parsed;
    }

    private function buildRRule(string $rrule, DateTimeImmutable $dtStart, ?DateTimeImmutable $untilLocal = null): RRule
    {
        if (! class_exists(RRule::class)) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'tasks.rrule_engine_unavailable',
                detail: 'rlanvin/php-rrule engine is unavailable.',
            );
        }

        try {
            $parsed = RRule::parseRfcString('DTSTART:'.$dtStart->format('Ymd\THis')."\nRRULE:".$rrule);
            $parsed['DTSTART'] = $dtStart;
            if ($untilLocal !== null && ! isset($parsed['COUNT']) && ! isset($parsed['UNTIL'])) {
                $parsed['UNTIL'] = $untilLocal;
            }

            return new RRule($parsed);
        } catch (InvalidArgumentException) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.invalid_rrule',
                detail: sprintf('Invalid RFC 5545 RRULE "%s".', $rrule),
            );
        }
    }
}
