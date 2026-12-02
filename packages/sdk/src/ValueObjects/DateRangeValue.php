<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\ValueObjects;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Closed date or date-time range expressed as ISO 8601 strings (`Y-m-d` or RFC 3339 / ATOM).
 *
 * Date-only bounds are interpreted as midnight UTC. The invariant `start <= end` is enforced.
 * No clock is ever consulted.
 */
final readonly class DateRangeValue
{
    private const array ACCEPTED_FORMATS = [DateTimeInterface::ATOM, '!Y-m-d'];

    /**
     * @throws InvalidArgumentException when a bound is malformed or the range is inverted
     */
    public function __construct(
        public string $startIso,
        public string $endIso,
    ) {
        $start = self::parse($startIso, 'startIso');
        $end = self::parse($endIso, 'endIso');

        if ($start > $end) {
            throw new InvalidArgumentException('DateRangeValue requires startIso <= endIso.');
        }
    }

    #[\NoDiscard]
    public function start(): DateTimeImmutable
    {
        return self::parse($this->startIso, 'startIso');
    }

    #[\NoDiscard]
    public function end(): DateTimeImmutable
    {
        return self::parse($this->endIso, 'endIso');
    }

    #[\NoDiscard]
    public function containsIso(string $iso): bool
    {
        $point = self::parse($iso, 'iso');

        return $point >= $this->start() && $point <= $this->end();
    }

    private static function parse(string $value, string $field): DateTimeImmutable
    {
        $utc = new DateTimeZone('UTC');

        foreach (self::ACCEPTED_FORMATS as $format) {
            $parsed = DateTimeImmutable::createFromFormat($format, $value, $utc);
            if ($parsed === false) {
                continue;
            }

            $errors = DateTimeImmutable::getLastErrors();
            if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
                continue;
            }

            return $parsed;
        }

        throw new InvalidArgumentException(sprintf(
            'DateRangeValue %s must be an ISO 8601 date (Y-m-d) or an RFC 3339 date-time.',
            $field,
        ));
    }
}
