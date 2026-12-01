<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Presentation\Http\Resources;

final class CalendarResource
{
    public static function calendar(object $row): array
    {
        return self::only($row, 'id', 'company_id', 'name', 'kind', 'owner_user_id', 'group_id', 'is_default', 'company_default_acl');
    }

    public static function event(object $row): array
    {
        return self::only($row, 'id', 'calendar_id', 'title', 'description', 'status', 'visibility', 'transparency', 'timezone',
            'dtstart_local', 'dtstart_utc', 'duration_seconds', 'rrule', 'dst_adjusted', 'series_root_id', 'split_from_event_id',
            'paired_crm_activity_id', 'buffer_before_minutes', 'buffer_after_minutes');
    }

    public static function resource(object $row): array
    {
        return self::only($row, 'id', 'calendar_id', 'kind', 'code', 'capacity', 'booking_window_days');
    }

    public static function sync(object $row): array
    {
        return self::only($row, 'id', 'calendar_id', 'provider', 'endpoint', 'secret_rotated_at', 'rotation_status');
    }

    private static function only(object $row, string ...$fields): array
    {
        return array_intersect_key((array) $row, array_fill_keys($fields, true));
    }
}
