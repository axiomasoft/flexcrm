<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Application\Services;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Calendar\Application\Actions\ReconcileCalDavPullAction;
use FlexCrm\Modules\Calendar\Contracts\CalDavTransport;
use FlexCrm\Modules\Calendar\Contracts\CalendarSyncStore;
use FlexCrm\Modules\Calendar\Domain\CalSyncJcsHasher;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use FlexCrm\Modules\Calendar\Contracts\CaldavCodec;
use FlexCrm\Modules\Calendar\Contracts\SyncKeyRing;
use FlexCrm\Modules\Calendar\Contracts\SyncSecretCipher;
use Throwable;

final readonly class CalDavThreePhaseSyncHandler
{
    public function __construct(private ScopedDatabasePort $database, private CalendarSyncStore $store,
        private CalDavTransport $transport, private CaldavCodec $codec, private CalSyncJcsHasher $hashes,
        private SyncKeyRing $keys, private SyncSecretCipher $cipher, private ReconcileCalDavPullAction $reconcile) {}

    public function execute(string $id): array
    {
        if ($this->database->isActive()) {
            throw new \LogicException('Calendar synchronization must start outside a database transaction.');
        }
        [$connection, $account, $reconcile] = $this->database->run(function () use ($id): array {
            $scope = $this->database->scope();
            $connection = $this->store->connection($this->database->connection(), $id);
            if ($connection->company_id !== $scope->scopeId || $connection->provider !== 'caldav') {
                throw CalendarProblems::missing();
            }

            return [$connection, $scope->accountId, $this->store->fenceExpiredClaims($this->database->connection(), $id)];
        });
        $key = $this->keys->key((int) $connection->secret_key_version);
        try {
            $credentials = $this->cipher->decrypt($key, $account, $id, (int) $connection->secret_key_version,
                hex2bin($connection->nonce_hex), hex2bin($connection->ciphertext_hex));
        } finally {
            sodium_memzero($key);
        }

        try {
            $deadline = hrtime(true) + 25_000_000_000;
            $pulled = $this->pull($connection, $credentials, $reconcile ? null : $connection->sync_cursor);
            $pushed = 0;
            while ($pushed < 50 && hrtime(true) < $deadline && ($claim = $this->claim($connection)) !== null) {
                $parsed = $this->codec->parse($claim->ical_data);
                $hash = $this->hashes->hash($parsed['semantics']);
                try {
                    $response = $this->transport->put($connection->endpoint, $credentials, $claim->href, $claim->ical_data, $claim->etag);
                } catch (Throwable) {
                    $this->finish($claim, 'reconcile', null, null);
                    throw CalendarProblems::fromCode('cal.sync.remote_unavailable', 503, 'The remote write requires reconciliation.');
                }
                $status = $response['status'];
                $success = $status >= 200 && $status < 300;
                $this->finish($claim, $success ? 'pushed' : ($status === 412 ? 'rebase' : 'reconcile'), $response['etag'], $success ? $hash : null);
                if (!$success) {
                    if ($status === 412) {
                        $connection = $this->freshConnection($connection);
                        $pulled += $this->pull($connection, $credentials, null);
                    }
                    break;
                }
                ++$pushed;
            }

            return ['pulled' => $pulled, 'pushed' => $pushed];
        } finally {
            sodium_memzero($credentials);
        }
    }

    private function pull(object $connection, string $credentials, ?string $cursor): int
    {
        $pull = $this->transport->pull($connection->endpoint, $credentials, $cursor);
        $decoded = [];
        foreach ($pull['items'] as $index => $item) {
            if ($item['ical'] !== null) {
                $decoded[$index] = $this->codec->parse($item['ical']);
            }
        }
        $this->database->run(function () use ($connection, $pull, $decoded): void {
            $db = $this->database->connection();
            $this->store->lockSync($db, $connection->id);
            $current = $this->store->connection($db, $connection->id, true);
            if ($current->sync_revision !== $connection->sync_revision) {
                throw CalendarProblems::contention();
            }
            $this->reconcile->execute($db, $current, $pull, $decoded);
        });

        return count($pull['items']);
    }

    private function claim(object $connection): ?object
    {
        return $this->database->run(function () use ($connection): ?object {
            $db = $this->database->connection();
            $current = $this->store->connection($db, $connection->id, true);
            if ($current->secret_key_version !== $connection->secret_key_version || $current->endpoint !== $connection->endpoint
                || $current->nonce_hex !== $connection->nonce_hex) {
                throw CalendarProblems::contention();
            }
            $claim = $this->store->claim($db, $connection->id);
            if ($claim === null) {
                return null;
            }
            $fields = $this->codec->parse($claim->ical_data)['fields'];
            $map = $this->store->map($db, $current, $fields['ical_uid']);
            $claim->href ??= (parse_url($connection->endpoint, PHP_URL_PATH) ?: '/').$claim->cal_event_id.'.ics';
            $this->store->updateMap($db, $map->id, ['cal_event_id' => $claim->cal_event_id, 'external_href' => $claim->href]);

            return $claim;
        });
    }

    private function finish(object $claim, string $status, ?string $etag, ?string $hash): void
    {
        $this->database->run(fn () => $this->store->finish($this->database->connection(), $claim, $status, $etag, $hash));
    }

    private function freshConnection(object $connection): object
    {
        $fresh = $this->database->run(fn (): object => $this->store->connection($this->database->connection(), $connection->id));
        if ($fresh->endpoint !== $connection->endpoint || $fresh->nonce_hex !== $connection->nonce_hex) {
            throw CalendarProblems::contention();
        }

        return $fresh;
    }
}
