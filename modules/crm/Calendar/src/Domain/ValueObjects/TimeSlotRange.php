<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Domain\ValueObjects;

use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;

/**
 * Half-open UTC time interval corresponding to PostgreSQL `tstzrange(..., '[)')`.
 */
final readonly class TimeSlotRange
{
    public DateTimeImmutable $startsAtUtc;

    public DateTimeImmutable $endsAtUtc;

    public function __construct(DateTimeImmutable $startsAt, DateTimeImmutable $endsAt)
    {
        $utc = new DateTimeZone('UTC');
        $start = $startsAt->setTimezone($utc);
        $end = $endsAt->setTimezone($utc);

        if ($start >= $end) {
            throw CalendarProblems::invalid('Time slot start must be strictly before end for tstzrange(..., \'[)\').');
        }

        $this->startsAtUtc = $start;
        $this->endsAtUtc = $end;
    }

    #[\NoDiscard]
    public static function fromIso8601(string $startsAtIso8601, string $endsAtIso8601): self
    {
        try {
            $start = new DateTimeImmutable($startsAtIso8601);
            $end = new DateTimeImmutable($endsAtIso8601);
        } catch (\Throwable) {
            throw CalendarProblems::invalid('Invalid ISO-8601 timestamp in TimeSlotRange.');
        }

        return new self($start, $end);
    }

    #[\NoDiscard]
    public function overlaps(self $other): bool
    {
        return $this->startsAtUtc < $other->endsAtUtc && $other->startsAtUtc < $this->endsAtUtc;
    }

    #[\NoDiscard]
    public function durationMinutes(): int
    {
        $seconds = $this->endsAtUtc->getTimestamp() - $this->startsAtUtc->getTimestamp();

        return intdiv($seconds, 60);
    }

    #[\NoDiscard]
    public function toPgTstzRange(): string
    {
        return sprintf(
            '[%s,%s)',
            $this->startsAtUtc->format('Y-m-d\TH:i:s\Z'),
            $this->endsAtUtc->format('Y-m-d\TH:i:s\Z'),
        );
    }
}
