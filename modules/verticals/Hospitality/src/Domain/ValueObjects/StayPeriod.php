<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Hospitality\Domain\ValueObjects;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Semi-open date interval `[check_in, check_out)` in UTC calendar dates (`Y-m-d`).
 * Enforces `checkIn < checkOut` so back-to-back stays `[D1, D2)` and `[D2, D3)` never overlap.
 */
final readonly class StayPeriod
{
    private const string DATE_PATTERN = '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/';

    public DateTimeImmutable $checkIn;
    public DateTimeImmutable $checkOut;

    public function __construct(
        string $checkInDate,
        string $checkOutDate,
    ) {
        $this->checkIn = self::parseDate($checkInDate, 'check_in');
        $this->checkOut = self::parseDate($checkOutDate, 'check_out');

        if ($this->checkIn >= $this->checkOut) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'hospitality.invalid_stay_period',
                detail: sprintf('Stay period check_in (%s) must be strictly before check_out (%s).', $checkInDate, $checkOutDate),
            );
        }
    }

    #[\NoDiscard]
    public static function fromDates(string $checkInDate, string $checkOutDate): self
    {
        return new self($checkInDate, $checkOutDate);
    }

    #[\NoDiscard]
    public static function fromPgDateRange(string $pgDaterange): self
    {
        $trimmed = trim($pgDaterange);
        if (preg_match('/\A\[([0-9]{4}-[0-9]{2}-[0-9]{2}),([0-9]{4}-[0-9]{2}-[0-9]{2})\)\z/', $trimmed, $m) === 1) {
            return new self($m[1], $m[2]);
        }

        throw new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'hospitality.invalid_stay_period',
            detail: sprintf('Expected canonical PG semi-open daterange [YYYY-MM-DD,YYYY-MM-DD), got "%s".', $pgDaterange),
        );
    }

    #[\NoDiscard]
    public function checkInDate(): string
    {
        return $this->checkIn->format('Y-m-d');
    }

    #[\NoDiscard]
    public function checkOutDate(): string
    {
        return $this->checkOut->format('Y-m-d');
    }

    #[\NoDiscard]
    public function toPgDateRange(): string
    {
        return sprintf('[%s,%s)', $this->checkInDate(), $this->checkOutDate());
    }

    #[\NoDiscard]
    public function nights(): int
    {
        return (int) $this->checkIn->diff($this->checkOut)->days;
    }

    #[\NoDiscard]
    public function containsDate(string $dateIso): bool
    {
        $point = self::parseDate($dateIso, 'date');

        return $point >= $this->checkIn && $point < $this->checkOut;
    }

    #[\NoDiscard]
    public function overlaps(self $other): bool
    {
        return $this->checkIn < $other->checkOut && $other->checkIn < $this->checkOut;
    }

    /**
     * @return list<string>
     */
    #[\NoDiscard]
    public function eachNight(): array
    {
        $nights = [];
        $cursor = $this->checkIn;
        $oneDay = new DateInterval('P1D');

        while ($cursor < $this->checkOut) {
            $nights[] = $cursor->format('Y-m-d');
            $cursor = $cursor->add($oneDay);
        }

        return $nights;
    }

    private static function parseDate(string $value, string $field): DateTimeImmutable
    {
        $trimmed = trim($value);
        if (preg_match(self::DATE_PATTERN, $trimmed) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'hospitality.invalid_date',
                detail: sprintf('Date field "%s" must be formatted as YYYY-MM-DD, got "%s".', $field, $value),
            );
        }

        $utc = new DateTimeZone('UTC');
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $trimmed, $utc);
        $errors = DateTimeImmutable::getLastErrors();

        if ($parsed === false
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $parsed->format('Y-m-d') !== $trimmed) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'hospitality.invalid_date',
                detail: sprintf('Date field "%s" is not a valid calendar date: "%s".', $field, $value),
            );
        }

        return $parsed;
    }
}
