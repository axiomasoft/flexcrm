<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Application\Services;

use DateTimeImmutable;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Calendar\Contracts\CalendarCredentialRouting;
use FlexCrm\Modules\Calendar\Contracts\CalendarDirectoryStore;
use FlexCrm\Modules\Calendar\Contracts\CalendarQuery;
use FlexCrm\Modules\Calendar\Contracts\PublicBookingStore;
use FlexCrm\Modules\Calendar\Domain\CalendarAclResolver as Acl;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;

final readonly class CalendarDirectoryService
{
    public function __construct(private ScopedDatabasePort $database, private AccessPipeline $access,
        private CalendarQuery $queries, private CalendarDirectoryStore $directory, private PublicBookingStore $booking,
        private CalendarCredentialRouting $routing) {}

    public function calendars(?string $id = null): array|object
    {
        $grant = $this->access->prepare('calendar.calendar.view', [], collection: $id === null);

        return $this->access->execute($grant, fn (Connection $db) => $id === null
            ? $this->queries->calendars($db, $this->database->scope(), Acl::VIEW)
            : $this->queries->calendar($db, $this->database->scope(), $id, Acl::VIEW));
    }

    public function save(?string $id, array $fields): object
    {
        $grant = $this->access->prepare('cal.calendar.edit', array_keys($fields), input: $fields);

        return $this->access->execute($grant, function (Connection $db) use ($id, $fields, $grant): object {
            $scope = $this->database->scope();
            $company = $scope->scopeId ?? throw CalendarProblems::denied();
            if ($id === null) {
                $id = (string) Str::uuid7();
                $fields += ['kind' => 'personal', 'caldav_uri' => $id];
                if ($grant->dataScope === 'own' && $fields['kind'] !== 'personal') {
                    throw CalendarProblems::denied();
                }
                $fields['owner_user_id'] = $scope->actorId ?? throw CalendarProblems::denied();
            } else {
                $existing = $this->queries->calendar($db, $scope, $id, Acl::EDIT, true);
                if (isset($fields['company_default_acl']) && $existing->owner_user_id !== $scope->actorId) {
                    throw CalendarProblems::denied();
                }
            }
            $this->directory->save($db, $company, $id, $fields);

            return $this->queries->calendar($db, $scope, $id, Acl::VIEW);
        });
    }

    public function delete(string $id): void
    {
        $grant = $this->access->prepare('cal.calendar.edit', []);
        $this->access->execute($grant, function (Connection $db) use ($id): void {
            $scope = $this->database->scope();
            $row = $this->queries->calendar($db, $scope, $id, Acl::EDIT, true);
            if ($row->owner_user_id !== $scope->actorId) {
                throw CalendarProblems::denied();
            }
            $this->directory->delete($db, $row->company_id, $id);
        });
    }

    public function share(string $id, array $input): void
    {
        $grant = $this->access->prepare('cal.calendar.edit', array_keys($input), input: $input);
        $this->access->execute($grant, function (Connection $db) use ($id, $input): void {
            $scope = $this->database->scope();
            $row = $this->queries->calendar($db, $scope, $id, Acl::EDIT, true);
            if ($row->owner_user_id !== $scope->actorId) {
                throw CalendarProblems::denied();
            }
            $this->directory->share($db, $row->company_id, $id, $input);
        });
    }

    public function resources(?string $id = null): array|object
    {
        $grant = $this->access->prepare('cal.resource.view', [], 'calendar.resource_booking', collection: $id === null);

        return $this->access->execute($grant, function (Connection $db) use ($id): array|object {
            $scope = $this->database->scope();
            if ($id !== null) {
                $row = $this->directory->resource($db, $id);
                $this->queries->calendar($db, $scope, $row->calendar_id, Acl::BUSY);

                return $row;
            }

            return $this->directory->resources($db, array_column($this->queries->calendars($db, $scope, Acl::BUSY), 'id'));
        });
    }

    public function saveResource(?string $id, array $fields, bool $delete = false): ?object
    {
        $grant = $this->access->prepare('cal.resource.manage', array_keys($fields), 'calendar.resource_booking', $fields);

        return $this->access->execute($grant, function (Connection $db) use ($id, $fields, $delete): ?object {
            $scope = $this->database->scope();
            $company = $scope->scopeId ?? throw CalendarProblems::denied();
            $existing = $id === null ? null : $this->directory->resource($db, $id);
            $calendar = $existing->calendar_id ?? $fields['calendar_id'] ?? throw CalendarProblems::invalid();
            $row = $this->queries->calendar($db, $scope, $calendar, Acl::EDIT, true);
            if ($row->kind !== 'resource' || (isset($fields['calendar_id']) && $fields['calendar_id'] !== $calendar)) {
                throw CalendarProblems::invalid();
            }
            if ($delete) {
                $this->directory->deleteResource($db, $company, $id);

                return null;
            }
            $id ??= (string) Str::uuid7();
            $this->directory->saveResource($db, $company, $id, $fields);

            return $this->directory->resource($db, $id);
        });
    }

    public function freeBusy(array $calendars, DateTimeImmutable $from, DateTimeImmutable $until): array
    {
        $grant = $this->access->prepare('cal.event.view_busy', [], collection: true);

        return $this->access->execute($grant,
            fn (Connection $db): array => $this->queries->busy($db, $this->database->scope(), $calendars, $from, $until));
    }

    public function publishBookingType(array $input): string
    {
        $fixed = $input['fixed_hosts'];
        $rr = $input['round_robin'] ?? [];
        if (count(array_unique([...$fixed, ...array_keys($rr)])) > 20 || ($fixed === [] && $rr === [])
            || ($input['assignment_mode'] === 'single' && count($fixed) !== 1)
            || ($input['assignment_mode'] !== 'round_robin' && $rr !== [])
            || array_filter(array_keys($rr), static fn ($key): bool => !Str::isUuid($key))) {
            throw CalendarProblems::invalid('Invalid booking hosts.');
        }
        // The UUID map is represented as a list of typed entries for recursive field authorization.
        $authorizationInput = $input;
        if (array_key_exists('round_robin', $input)) {
            $authorizationInput['round_robin'] = [];
            foreach ($rr as $host => $weight) {
                $authorizationInput['round_robin'][] = ['host_id' => $host, 'weight' => $weight];
            }
        }
        $grant = $this->access->prepare('cal.booking.manage',
            [...array_keys($input), 'round_robin.host_id', 'round_robin.weight'], input: $authorizationInput);
        $fields = array_diff_key($input, ['fixed_hosts' => true, 'round_robin' => true]) + [
            'fixed_host_user_ids' => '{'.implode(',', $fixed).'}', 'rr_hosts_jsonb' => json_encode((object) $rr, JSON_THROW_ON_ERROR),
            'is_public' => true,
        ];

        $token = bin2hex(random_bytes(32));
        $scope = $this->database->run($this->database->scope(...));
        $this->routing->booking($token, $scope);
        $this->access->execute($grant, function (Connection $db) use ($token, $fields): void {
            $this->booking->create($db, $this->database->scope()->scopeId ?? throw CalendarProblems::denied(), $token, $fields);
        });

        return $token;
    }
}
