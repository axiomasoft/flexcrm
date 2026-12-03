<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Application\Services;

use DateTimeImmutable;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Calendar\Contracts\CalendarQuery;
use FlexCrm\Modules\Calendar\Contracts\CalendarSyncStore;
use FlexCrm\Modules\Calendar\Domain\CalendarAclResolver as Acl;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use FlexCrm\Modules\Calendar\Contracts\SyncKeyRing;
use FlexCrm\Modules\Calendar\Contracts\CalDavTransport;
use FlexCrm\Modules\Calendar\Contracts\SyncSecretCipher;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;

final readonly class ManageSyncConnectionsService
{
    public function __construct(private ScopedDatabasePort $database, private AccessPipeline $access, private CalendarQuery $query,
        private CalendarSyncStore $store, private CalendarWakeupScheduler $wakeups, private SyncKeyRing $keys,
        private SyncSecretCipher $cipher, private CalDavTransport $transport, private CalDavThreePhaseSyncHandler $sync) {}

    public function read(?string $id): array|object
    {
        $grant = $this->access->prepare('cal.sync.manage', [], 'calendar.external_sync', collection: $id === null);

        return $this->access->execute($grant, function (Connection $db) use ($id): array|object {
            if ($id !== null) {
                return $this->authorizedConnection($db, $id);
            }
            $calendars = $this->query->calendars($db, $this->database->scope(), Acl::EDIT);

            return $this->store->connections($db, array_column($calendars, 'id'));
        });
    }

    public function save(?string $id, array $input): object
    {
        $fields = array_diff_key($input, ['username' => true, 'password' => true]);
        $grant = $this->access->prepare('cal.sync.manage', array_keys($fields), 'calendar.external_sync', $fields);
        $key = null;
        if (isset($fields['endpoint'])) {
            $this->transport->validateEndpoint($fields['endpoint']);
        }
        if (isset($input['username'], $input['password'])) {
            $version = $this->keys->activeVersion();
            $key = $this->keys->key($version);
        }
        $creating = $id === null;
        $id ??= (string) Str::uuid7();
        if ($key !== null) {
            $secret = json_encode([$input['username'], $input['password']], JSON_THROW_ON_ERROR);
            try {
                $sealed = $this->cipher->encrypt($key, $grant->accountId, $id, $version, $secret);
                $fields += ['nonce_hex' => bin2hex($sealed['nonce']), 'ciphertext_hex' => bin2hex($sealed['ciphertext']),
                    'secret_key_version' => $version, 'secret_rotated_at' => (new DateTimeImmutable())->format(DATE_ATOM),
                    'rotation_status' => 'ok'];
            } finally {
                sodium_memzero($key);
                sodium_memzero($secret);
            }
        }

        return $this->access->execute($grant, function (Connection $db) use ($creating, $id, $fields): object {
            $scope = $this->database->scope();
            $company = $scope->scopeId ?? throw CalendarProblems::denied();
            $this->store->lockSync($db, $id);
            $calendar = $creating ? ($fields['calendar_id'] ?? throw CalendarProblems::invalid())
                : $this->authorizedConnection($db, $id, true)->calendar_id;
            $this->query->calendar($db, $scope, $calendar, Acl::EDIT);
            $this->store->save($db, $company, $id, $fields + ['provider' => 'caldav']);
            $saved = $this->authorizedConnection($db, $id);
            if (isset($fields['nonce_hex'])) {
                $this->wakeups->rotation($db, $company, $id, new DateTimeImmutable($saved->secret_rotated_at));
            }

            return $saved;
        });
    }

    public function delete(string $id): void
    {
        $grant = $this->access->prepare('cal.sync.manage', [], 'calendar.external_sync', []);
        $this->access->execute($grant, function (Connection $db) use ($id): void {
            $this->store->lockSync($db, $id);
            $row = $this->authorizedConnection($db, $id, true);
            $this->store->delete($db, $row->company_id, $id);
        });
    }

    public function synchronize(string $id): array
    {
        $this->read($id);

        return $this->sync->execute($id);
    }

    private function authorizedConnection(Connection $db, string $id, bool $lock = false): object
    {
        $row = $this->store->connection($db, $id, $lock);
        $this->query->calendar($db, $this->database->scope(), $row->calendar_id, Acl::EDIT);

        return $row;
    }
}
