<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Infrastructure\Repositories;

use DateTimeImmutable;
use FlexCrm\Modules\Calendar\Contracts\PublicBookingStore;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;

final class PgPublicBookingRepository implements PublicBookingStore
{
    public function resolve(Connection $db, string $company, string $token, bool $lock): object
    {
        $resolved = $db->selectOne('SELECT * FROM office_ops.resolve_public_booking_token(?)', [$token], false);
        if ($resolved === null || $resolved->company_id !== $company) {
            throw CalendarProblems::missing();
        }

        return $db->table('office_ops.cal_booking_types')->useWritePdo()->where([
            'id' => $resolved->booking_type_id, 'company_id' => $company, 'is_public' => true, 'public_token' => hash('sha256', $token),
        ])->selectRaw('*, to_json(fixed_host_user_ids) AS fixed_hosts')
            ->when($lock, static fn ($query) => $query->lockForUpdate())->first() ?? throw CalendarProblems::missing();
    }

    public function hostBusy(Connection $db, string $company, array $hosts, DateTimeImmutable $from, DateTimeImmutable $until): array
    {
        $result = array_fill_keys($hosts, []);
        $range = [$from->format(DATE_ATOM), $until->format(DATE_ATOM)];
        $events = $db->table('office_ops.cal_event_instances as i')->useWritePdo()
            ->join('office_ops.cal_calendars as c', 'i.calendar_id', '=', 'c.id')
            ->where('i.company_id', $company)->whereIn('c.owner_user_id', $hosts)
            ->where('i.status', '<>', 'cancelled')->where('i.transparency', 'opaque')
            ->whereRaw("i.buffered_slot && pg_catalog.tstzrange(?::timestamptz, ?::timestamptz, '[)')", $range)
            ->selectRaw('c.owner_user_id AS host, lower(i.buffered_slot) AS starts_at, upper(i.buffered_slot) AS ends_at');
        $holds = $db->table('office_ops.cal_booking_holds')->useWritePdo()
            ->where('company_id', $company)->whereIn('assigned_host_user_id', $hosts)
            ->whereRaw("(status = 'confirmed' OR (status = 'held' AND held_until > pg_catalog.clock_timestamp()))")
            ->whereRaw("slot && pg_catalog.tstzrange(?::timestamptz, ?::timestamptz, '[)')", $range)
            ->selectRaw('assigned_host_user_id AS host, lower(slot) AS starts_at, upper(slot) AS ends_at');
        foreach ($events->unionAll($holds)->cursor() as $row) {
            $result[$row->host][] = ['start' => (new DateTimeImmutable($row->starts_at))->getTimestamp(),
                'end' => (new DateTimeImmutable($row->ends_at))->getTimestamp(), 'transparency' => 'opaque', 'status' => 'confirmed'];
        }

        return $result;
    }

    public function lockHosts(Connection $db, string $company, array $hosts): void
    {
        sort($hosts, SORT_STRING);
        foreach (array_unique($hosts) as $host) {
            $key = unpack('N', hash('sha256', $company.'|'.$host, true))[1];
            if ($db->scalar('SELECT pg_catalog.pg_try_advisory_xact_lock(9030, ?::integer)',
                [$key > 2147483647 ? $key - 4294967296 : $key], false) !== true) {
                throw CalendarProblems::contention();
            }
        }
        $db->table('office_ops.cal_booking_holds')->where('company_id', $company)
            ->whereIn('assigned_host_user_id', $hosts)->where('status', 'held')
            ->whereRaw('held_until <= pg_catalog.clock_timestamp()')->update(['status' => 'expired']);
    }

    public function activeCount(Connection $db, object $type): int
    {
        return $db->table('office_ops.cal_booking_holds')->useWritePdo()->where('company_id', $type->company_id)
            ->where('booking_type_id', $type->id)->where('status', 'held')
            ->whereRaw('held_until > pg_catalog.clock_timestamp()')->distinct()->count('booking_group_id');
    }

    public function hold(Connection $db, object $type, array $hosts, DateTimeImmutable $from, DateTimeImmutable $until,
        DateTimeImmutable $expires, string $capabilityHash): string
    {
        $id = (string) Str::uuid7();
        $db->table('office_ops.cal_booking_holds')->insert(array_map(static fn (string $host): array => [
            'id' => (string) Str::uuid7(), 'booking_group_id' => $id,
            'company_id' => $type->company_id, 'booking_type_id' => $type->id, 'assigned_host_user_id' => $host,
            'slot' => sprintf('[%s,%s)', $from->format(DATE_ATOM), $until->format(DATE_ATOM)),
            'held_until' => $expires->format(DATE_ATOM), 'guest_capability_hash' => $capabilityHash,
        ], $hosts));

        return $id;
    }

    public function confirm(Connection $db, object $type, string $id, string $hash, string $maskedIp, string $consentVersion): void
    {
        $rows = $db->table('office_ops.cal_booking_holds')->useWritePdo()
            ->where(['company_id' => $type->company_id, 'booking_type_id' => $type->id, 'booking_group_id' => $id,
                'guest_capability_hash' => $hash])->orderBy('id')->lockForUpdate()
            ->selectRaw('*, held_until > pg_catalog.clock_timestamp() AS still_held')->get();
        if ($rows->isEmpty()) {
            throw CalendarProblems::missing();
        }
        foreach ($rows as $hold) {
            if ($hold->status === 'confirmed') {
                continue;
            }
            if ($hold->status !== 'held' || !$hold->still_held) {
                throw CalendarProblems::fromCode('cal.booking.hold_expired', 409, 'The booking hold has expired.');
            }
            $consent = (string) Str::uuid7();
            $db->table('office_ops.cal_booking_consents')->insert([
                'id' => $consent, 'company_id' => $type->company_id, 'hold_id' => $hold->id, 'booking_type_id' => $type->id,
                'pdn_consent_version' => $consentVersion, 'pdn_consent_text_sha256' => $type->pdn_consent_text_sha256,
                'guest_ip_masked' => $maskedIp,
            ]);
            $db->table('office_ops.cal_booking_holds')->where('id', $hold->id)
                ->update(['status' => 'confirmed', 'consent_id' => $consent]);
        }
    }

    public function create(Connection $db, string $company, string $token, array $fields): void
    {
        $db->table('office_ops.cal_booking_types')->insert(['company_id' => $company, 'public_token' => hash('sha256', $token)] + $fields);
    }

    public function expire(Connection $db, string $company, string $id): bool
    {
        return $db->table('office_ops.cal_booking_holds')->where(['company_id' => $company, 'booking_group_id' => $id, 'status' => 'held'])
            ->whereRaw('held_until <= pg_catalog.clock_timestamp()')->update(['status' => 'expired']) > 0;
    }
}
