<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Infrastructure\Recurrence;

use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use FlexCrm\Modules\Calendar\Domain\RruleFirewall;
use InvalidArgumentException;
use RRule\RRule;

/**
 * Expands RFC 5545 RRULE recurrences via `rlanvin/php-rrule ^3.0` guarded by `RruleFirewall`.
 */
final readonly class RlanvinCalendarRruleExpander
{
    public function __construct(
        private RruleFirewall $firewall = new RruleFirewall(),
    ) {}

    /**
     * @return list<DateTimeImmutable> UTC occurrence start timestamps in `[$fromUtc, $untilUtc)`
     */
    #[\NoDiscard]
    public function expandUtc(
        DateTimeImmutable $dtStartLocal,
        string $timezone,
        ?string $rrule,
        DateTimeImmutable $fromUtc,
        DateTimeImmutable $untilUtc,
    ): array {
        if ($fromUtc >= $untilUtc) {
            return [];
        }

        $zone = $this->parseTimezone($timezone);
        $startLocal = DateTimeImmutable::createFromFormat(
            '!Y-m-d H:i:s',
            $dtStartLocal->format('Y-m-d H:i:s'),
            $zone,
        );
        if ($startLocal === false) {
            throw CalendarProblems::invalid('Invalid recurrence start date.');
        }

        if ($rrule === null || trim($rrule) === '') {
            $utc = $startLocal->setTimezone(new DateTimeZone('UTC'));

            return ($utc >= $fromUtc && $utc < $untilUtc) ? [$utc] : [];
        }

        $parts = $this->firewall->parse($rrule);
        $utcZone = new DateTimeZone('UTC');

        if (class_exists(RRule::class)) {
            try {
                $engine = new RRule($parts + [
                    'DTSTART' => $startLocal,
                ]);

                $occurrences = [];
                $steps = 0;
                foreach ($engine as $occ) {
                    if (++$steps > RruleFirewall::MAX_CANDIDATE_STEPS) {
                        throw CalendarProblems::invalidRrule('Recurrence expansion exceeded candidate step limit.');
                    }
                    $occUtc = DateTimeImmutable::createFromInterface($occ)->setTimezone($utcZone);
                    if ($occUtc >= $untilUtc) {
                        break;
                    }
                    if ($occUtc >= $fromUtc) {
                        $occurrences[] = $occUtc;
                        if (count($occurrences) >= RruleFirewall::MAX_INSTANCES) {
                            throw CalendarProblems::invalidRrule('Recurrence expansion exceeded instance limit.');
                        }
                    }
                }

                return $occurrences;
            } catch (InvalidArgumentException) {
                throw CalendarProblems::invalidRrule('Invalid RFC 5545 RRULE expression.');
            }
        }

        return $this->expandSimpleFallback($parts, $startLocal, $fromUtc, $untilUtc);
    }

    private function parseTimezone(string $timezone): DateTimeZone
    {
        try {
            return new DateTimeZone(trim($timezone));
        } catch (\Throwable) {
            throw CalendarProblems::invalid(sprintf('Invalid IANA timezone "%s".', $timezone));
        }
    }

    /**
     * Bounded pure-PHP fallback for basic FREQ=DAILY|WEEKLY|MONTHLY|YEARLY when vendor is absent.
     *
     * @param array<string, string> $parts
     * @return list<DateTimeImmutable>
     */
    private function expandSimpleFallback(
        array $parts,
        DateTimeImmutable $startLocal,
        DateTimeImmutable $fromUtc,
        DateTimeImmutable $untilUtc,
    ): array {
        $freq = strtoupper($parts['FREQ'] ?? 'DAILY');
        $interval = max(1, (int) ($parts['INTERVAL'] ?? '1'));
        $count = isset($parts['COUNT']) ? max(1, (int) $parts['COUNT']) : RruleFirewall::MAX_INSTANCES;
        $untilLimit = isset($parts['UNTIL']) ? $this->firewall->until($parts['UNTIL']) : null;
        $utcZone = new DateTimeZone('UTC');

        $spec = match ($freq) {
            'DAILY' => "+{$interval} days",
            'WEEKLY' => "+{$interval} weeks",
            'MONTHLY' => "+{$interval} months",
            'YEARLY' => "+{$interval} years",
            default => throw CalendarProblems::invalidRrule('Unsupported RRULE frequency.'),
        };

        $occurrences = [];
        $cursor = $startLocal;
        for ($i = 0; $i < $count && $i < RruleFirewall::MAX_INSTANCES; ++$i) {
            $utc = $cursor->setTimezone($utcZone);
            if ($untilLimit !== null && $utc > $untilLimit) {
                break;
            }
            if ($utc >= $untilUtc) {
                break;
            }
            if ($utc >= $fromUtc) {
                $occurrences[] = $utc;
            }
            $cursor = $cursor->modify($spec);
        }

        return $occurrences;
    }
}
