<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Application\Services;

use DateTimeImmutable;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Calendar\Contracts\PublicBookingRateLimiter;
use FlexCrm\Modules\Calendar\Contracts\PublicBookingStore;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use FlexCrm\Modules\Calendar\Domain\FreeBusySweepLine;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;

final readonly class PublicBookingHandler
{
    public function __construct(
        private ScopedDatabasePort $database,
        private PublicBookingRateLimiter $limiter,
        private PublicBookingStore $store,
        private FreeBusySweepLine $availability,
        private CalendarWakeupScheduler $wakeups,
    ) {}

    public function slots(string $token, string $ip, DateTimeImmutable $from, DateTimeImmutable $until): array
    {
        return $this->withToken($token, $ip, false, function (Connection $db, object $type) use ($from, $until): array {
            [$fixed, $roundRobin] = $this->hosts($type);
            $slots = $this->available($db, $type, $fixed, $roundRobin, $from, $until);
            $slots = $this->availability->slots($slots, $type->duration_minutes * 60);
            $result = array_map(static fn (array $slot): array => [
                'start' => gmdate(DATE_ATOM, $slot['start']), 'end' => gmdate(DATE_ATOM, $slot['end']),
            ], $slots);

            return ['slots' => $result, 'consent_version' => $type->pdn_consent_version,
                'consent_text_sha256' => $type->pdn_consent_text_sha256];
        });
    }

    public function hold(string $token, string $ip, DateTimeImmutable $start): array
    {
        $capability = bin2hex(random_bytes(32));
        try {
            return $this->withToken($token, $ip, true, function (Connection $db, object $type) use ($start, $capability): array {
                if ($this->store->activeCount($db, $type) >= 5) {
                    throw CalendarProblems::fromCode('cal.booking.rate_limited', 429, 'The booking page has too many active holds.');
                }
                [$fixed, $roundRobin, $weights] = $this->hosts($type);
                $this->store->lockHosts($db, $type->company_id, [...$fixed, ...$roundRobin]);
                $duration = $type->duration_minutes * 60;
                $end = $start->setTimestamp($start->getTimestamp() + $duration);
                $slots = $this->available($db, $type, $fixed, $roundRobin, $start, $end);
                $slots = $this->availability->slots($slots, $duration);
                $hosts = $slots[0]['hosts'] ?? [];
                if (count($slots) !== 1 || $slots[0]['start'] !== $start->getTimestamp()
                    || $slots[0]['end'] !== $end->getTimestamp()) {
                    throw $this->unavailable();
                }
                if ($hosts !== []) {
                    $fixed[] = $this->choose($hosts, $weights, $capability);
                }
                $expires = new DateTimeImmutable('+'.$type->hold_ttl_seconds.' seconds');
                $id = $this->store->hold($db, $type, array_values(array_unique($fixed)), $start, $end, $expires, hash('sha256', $capability));
                $this->wakeups->publicHold($db, $type->company_id, $id, $expires);

                return ['id' => $id, 'hold_token' => $capability, 'expires_at' => $expires->format(DATE_ATOM)];
            });
        } catch (QueryException $error) {
            if (($error->errorInfo[0] ?? null) === '23P01') {
                throw $this->unavailable();
            }

            throw $error;
        }
    }

    public function confirm(string $token, string $ip, string $id, string $capability, bool $consent, string $version): void
    {
        $this->withToken($token, $ip, true, function (Connection $db, object $type) use ($id, $capability, $consent, $version, $ip): void {
            if (!$consent || !hash_equals($type->pdn_consent_version, $version)) {
                throw CalendarProblems::fromCode('cal.booking.consent_required', 422, 'Separate personal-data consent is required.');
            }
            $this->store->confirm($db, $type, $id, hash('sha256', $capability), $this->mask($ip), $version);
        });
    }

    private function withToken(string $token, string $ip, bool $lock, callable $work): mixed
    {
        $this->limiter->consume($token, $ip);
        if (!preg_match('/\A[0-9a-f]{64}\z/', $token)) {
            throw CalendarProblems::missing();
        }

        return $this->database->run(function () use ($token, $lock, $work): mixed {
            $db = $this->database->connection();
            $scope = $this->database->scope();
            $company = $scope->scopeId ?? throw CalendarProblems::missing();

            return $work($db, $this->store->resolve($db, $company, $token, $lock));
        });
    }

    private function available(Connection $db, object $type, array $fixed, array $rr, DateTimeImmutable $from, DateTimeImmutable $until): array
    {
        $now = new DateTimeImmutable();
        if ($from->getTimestamp() < $now->getTimestamp() - 1 || $until > $now->modify('+366 days')
            || $from >= $until || $until->getTimestamp() - $from->getTimestamp() > 62 * 86400) {
            throw CalendarProblems::invalid('Invalid public booking window.');
        }
        $hosts = array_unique([...$fixed, ...$rr]);
        $busy = $this->store->hostBusy($db, $type->company_id, $hosts, $from, $until);

        return $this->availability->available($from->getTimestamp(), $until->getTimestamp(), $busy, $fixed, $rr);
    }

    private function hosts(object $type): array
    {
        $fixed = json_decode($type->fixed_hosts, true, flags: JSON_THROW_ON_ERROR);
        $weights = $type->assignment_mode === 'round_robin' ? json_decode($type->rr_hosts_jsonb, true, flags: JSON_THROW_ON_ERROR) : [];
        $rr = array_keys($weights);
        if (count(array_unique([...$fixed, ...$rr])) > 20 || ($fixed === [] && $rr === [])
            || ($type->assignment_mode === 'single' && count($fixed) !== 1)
            || array_filter($weights, static fn ($value) => !is_int($value) || $value < 1 || $value > 10000)) {
            throw CalendarProblems::missing();
        }

        return [$fixed, $rr, $weights];
    }

    private function choose(array $hosts, array $weights, string $seed): string
    {
        $total = array_sum(array_intersect_key($weights, array_fill_keys($hosts, true)));
        $position = unpack('N', hash('sha256', $seed, true))[1] % $total;
        foreach ($hosts as $host) {
            $position -= $weights[$host];
            if ($position < 0) {
                return $host;
            }
        }

        throw $this->unavailable();
    }

    private function mask(string $ip): string
    {
        $binary = inet_pton($ip);
        if ($binary === false) {
            throw CalendarProblems::invalid();
        }
        $bytes = strlen($binary) === 4 ? 3 : 6;

        return inet_ntop(substr($binary, 0, $bytes).str_repeat("\0", strlen($binary) - $bytes)).'/'.($bytes * 8);
    }

    private function unavailable(): DomainProblem
    {
        return CalendarProblems::fromCode('cal.booking.slot_conflict', 409, 'The requested time is unavailable.');
    }
}
