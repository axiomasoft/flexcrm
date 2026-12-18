<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Services;

use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\Notifications\Domain\NotificationInput;

final class NotificationDeliveryPolicy
{
    public const array CHANNELS = ['in_app', 'email', 'push', 'sms'];

    public function __construct(private readonly bool $emailAvailable = false) {}

    public function available(string $channel): bool
    {
        return $channel === 'in_app' || ($channel === 'email' && $this->emailAvailable);
    }

    /** @return array{mode: string, reason: string, nextAt: ?string, source: string} */
    public function decide(
        string $category,
        string $channel,
        DateTimeImmutable $at,
        ?object $preference,
        bool $available,
        bool $muted = false,
        bool $mandatory = false,
        ?DateTimeImmutable $createdAt = null,
    ): array {
        $mandatory = $mandatory || NotificationInput::mandatory($category);
        if (!$available) {
            return $this->result('off', 'channel_unavailable', null, 'availability');
        }
        if ($mandatory) {
            return $this->result('instant', 'mandatory', $at, 'mandatory');
        }
        if ($muted) {
            return $this->result('off', 'entity_muted', null, 'entity');
        }

        $modes = (array) ($preference->channel_modes ?? []);
        $mode = $modes[$channel] ?? $preference->digest_mode ?? 'instant';
        $source = isset($modes[$channel]) ? 'channel' : ($preference === null ? 'default' : 'category');
        $quiet = $preference->quiet_hours_json ?? null;
        if ($mode === 'off') {
            return $this->result('off', 'channel_disabled', null, $source);
        }
        $quietNow = $this->quietEnd($at, $quiet) !== null;
        $window = in_array($mode, ['hourly', 'daily'], true)
            ? $this->localWindowEnd($createdAt ?? $at, $mode, $quiet['timezone'] ?? 'UTC')
            : $at;
        $next = $window > $at ? $window : $at;
        $next = $this->quietEnd($next, $quiet) ?? $next;
        if ($next > $at) {
            return $this->result('deferred', $quietNow ? 'quiet_hours' : 'digest', $next, $source);
        }

        return $this->result($mode, $mode === 'instant' ? 'enabled' : 'digest_due', $at, $source);
    }

    public function windowEnd(DateTimeImmutable $at, string $mode): DateTimeImmutable
    {
        $seconds = $mode === 'daily' ? 86400 : 3600;

        return $at->setTimestamp((intdiv($at->getTimestamp(), $seconds) + 1) * $seconds);
    }

    /** Local cadence uses actual instants; operation/window identity remains separately persisted in UTC. */
    public function localWindowEnd(DateTimeImmutable $at, string $mode, string $timezone): DateTimeImmutable
    {
        $zone = new DateTimeZone($timezone);
        $local = $at->setTimezone($zone);
        // Treat wall-clock fields as a sortable timestamp without assigning an ambiguous DST offset.
        $wall = new DateTimeImmutable($local->format('Y-m-d H:i:s'), new DateTimeZone('UTC'));
        $target = $this->windowEnd($wall, $mode)->getTimestamp();
        $minute = intdiv($at->getTimestamp(), 60) * 60;
        for ($offset = 60; $offset <= 3 * 86400; $offset += 60) {
            $candidate = $at->setTimestamp($minute + $offset);
            $candidateWall = new DateTimeImmutable($candidate->setTimezone($zone)->format('Y-m-d H:i:s'), new DateTimeZone('UTC'));
            if ($candidateWall->getTimestamp() >= $target) {
                return $candidate;
            }
        }

        throw new \LogicException('Local digest window did not terminate.');
    }

    private function quietEnd(DateTimeImmutable $at, ?array $quiet): ?DateTimeImmutable
    {
        if (!isset($quiet['timezone'], $quiet['start_minute'], $quiet['end_minute'])) {
            return null;
        }
        $zone = new DateTimeZone($quiet['timezone']);
        $start = $quiet['start_minute'];
        $end = $quiet['end_minute'];
        if (!$this->isQuiet($at, $zone, $start, $end)) {
            return null;
        }
        // Iterate real minute boundaries so a skipped or repeated local hour is handled
        // without interpreting an ambiguous local timestamp as a fixed UTC offset.
        $minute = intdiv($at->getTimestamp(), 60) * 60;
        for ($offset = 60; $offset <= 3 * 86400; $offset += 60) {
            $candidate = $at->setTimestamp($minute + $offset);
            if (!$this->isQuiet($candidate, $zone, $start, $end)) {
                return $candidate;
            }
        }

        throw new \LogicException('Quiet period did not terminate.');
    }

    private function isQuiet(DateTimeImmutable $at, DateTimeZone $zone, int $start, int $end): bool
    {
        $local = $at->setTimezone($zone);
        $minutes = (int) $local->format('G') * 60 + (int) $local->format('i');

        return $start < $end ? $minutes >= $start && $minutes < $end
            : $start > $end && ($minutes >= $start || $minutes < $end);
    }

    private function result(string $mode, string $reason, ?DateTimeImmutable $next, string $source): array
    {
        return ['mode' => $mode, 'reason' => $reason, 'nextAt' => $next?->format(DATE_ATOM), 'source' => $source];
    }
}
