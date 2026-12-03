<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Presentation\Http\Requests;

use DateTimeImmutable;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

final class CalendarRequest
{
    public const array INSTANT = ['string', 'date_format:Y-m-d\TH:i:sP,Y-m-d\TH:i:s\Z'];

    public static function validated(Request $request, array $rules, bool $query = false): array
    {
        if (!$query && !$request->isJson()) {
            throw CalendarProblems::invalid('A JSON request body is required.');
        }
        $input = $query ? $request->query() : $request->json()->all();
        $allowed = array_filter(array_keys($rules), static fn (string $key): bool => !str_contains($key, '.'));
        if (array_diff(array_keys($input), $allowed) !== []) {
            throw CalendarProblems::invalid('The calendar request contains unknown fields.');
        }
        $validator = Validator::make($input, $rules);
        if ($validator->fails()) {
            throw CalendarProblems::invalid();
        }

        return $validator->validated();
    }

    /** @return array{DateTimeImmutable,DateTimeImmutable} */
    public static function dates(array $input): array
    {
        return [new DateTimeImmutable($input['from']), new DateTimeImmutable($input['until'])];
    }

    public static function window(): array
    {
        return ['from' => ['required', ...self::INSTANT], 'until' => ['required', ...self::INSTANT]];
    }

    public static function event(bool $create): array
    {
        $mode = $create ? 'required' : 'sometimes';

        return [
            'calendar_id' => [$mode, 'uuid'], 'title' => [$mode, 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:12000'], 'dtstart_local' => [$mode, 'date_format:Y-m-d H:i:s,Y-m-d\TH:i:s'],
            'timezone' => [$mode, 'string', 'max:75'], 'duration_seconds' => [$mode, 'integer', 'between:1,31622400'],
            'rrule' => ['nullable', 'string', 'max:4096'], 'status' => ['in:tentative,confirmed,cancelled'],
            'visibility' => ['in:default,public,private,confidential'], 'transparency' => ['in:opaque,transparent'],
            'buffer_before_minutes' => ['integer', 'between:0,120'], 'buffer_after_minutes' => ['integer', 'between:0,120'],
            'scope' => ['in:this_only,this_and_following,all'], 'recurrence_id' => self::INSTANT,
            'reminders' => ['array', 'list', 'max:10'],
            'reminders.*' => ['integer:strict', 'between:0,43200', 'distinct'],
            'crm_entity' => ['array:id,type'], 'crm_entity.id' => ['required_with:crm_entity', 'uuid'],
            'crm_entity.type' => ['required_with:crm_entity', 'in:deal'],
        ];
    }

    public static function resource(bool $create): array
    {
        $mode = $create ? 'required' : 'sometimes';

        return [
            'calendar_id' => [$mode, 'uuid'], 'kind' => [$mode, 'in:meeting_room,equipment,vehicle'],
            'code' => [$mode, 'string', 'max:100'], 'capacity' => [$mode, 'integer', 'min:1', 'max:100000'],
            'booking_window_days' => ['integer', 'between:1,365'],
        ];
    }

    public static function syncConnection(bool $create): array
    {
        return [
            'calendar_id' => [$create ? 'required' : 'prohibited', 'uuid'], 'endpoint' => [$create ? 'required' : 'prohibited', 'url:https', 'max:1024'],
            'username' => [$create ? 'required' : 'required_with:password', 'string', 'max:255', 'not_regex:/[:\x00-\x1f]/'],
            'password' => [$create ? 'required' : 'required_with:username', 'string', 'max:1024', 'not_regex:/[\x00-\x1f]/'],
        ];
    }
}
