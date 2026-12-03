<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Infrastructure\Outbox;

use Closure;
use FlexChassis\Kernel\Database\ExternalIoGuard;
use FlexChassis\Kernel\Database\TransactionState;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Outbox\Support\ErrorRedactor;
use FlexChassis\Outbox\Writer\OutboxIoInTransactionException;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexCrm\Modules\Projects\Application\Services\ProjectProvisioningOrchestrator;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectRepository;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use stdClass;
use Throwable;

/**
 * Fenced outbox worker for `projects.outbox_events` (`S04`, `S06`, `ADR-N14`, 0 PG `LISTEN/NOTIFY`).
 *
 * - Enforces `TransactionState::isOpen($db) === false` before dispatching remote Wire effects (`S04`).
 * - Sweeps expired `leased` rows strictly to `uncertain` (`S06`: never blindly back to `pending`).
 * - Claims rows in TX1 via `FOR UPDATE SKIP LOCKED` with monotonic `fencing_token` + `lease_token`.
 * - Verifies `(lease_token, fencing_token)` CAS in TX2 when settling `published|uncertain|pending|dead_letter`.
 */
final readonly class ProjectOutboxWorker
{
    public const int MAX_ATTEMPTS = 12;

    public const int DEFAULT_LEASE_TTL_SECONDS = 30;

    public const int DEFAULT_BUDGET_MS = 3000;

    /**
     * @param (Closure(): int)|null $nowNs
     */
    public function __construct(
        private ProjectProvisioningOrchestrator $orchestrator,
        private ProjectRepository $projects,
        private ?Closure $nowNs = null,
    ) {}

    /**
     * @return array{
     *     expired_to_uncertain: int,
     *     claimed: int,
     *     published: int,
     *     uncertain: int,
     *     retried: int,
     *     dead_lettered: int
     * }
     */
    #[\NoDiscard]
    public function processBatch(
        ConnectionInterface $db,
        string $workerId,
        int $limit = 10,
        int $leaseTtlSeconds = self::DEFAULT_LEASE_TTL_SECONDS,
        ?WireDeadlineBudget $budget = null,
    ): array {
        if (trim($workerId) === '' || $limit < 1 || $leaseTtlSeconds < 1) {
            throw new InvalidArgumentException('ProjectOutboxWorker requires non-empty workerId, positive limit, and positive leaseTtlSeconds.');
        }

        if (TransactionState::isOpen($db)) {
            throw new OutboxIoInTransactionException('ProjectOutboxWorker::processBatch() must start outside any open database transaction (S04).');
        }

        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
        }

        $expiredCount = $this->expireStaleLeasesToUncertain($db);
        $claimedRows = $this->claimPendingBatch($db, $workerId, $limit, $leaseTtlSeconds);

        $published = 0;
        $uncertain = 0;
        $retried = 0;
        $deadLettered = 0;

        foreach ($claimedRows as $row) {
            ExternalIoGuard::assertOutsideTransaction($db, 'ProjectOutboxWorker::dispatch');

            $eventId = (string) $row['id'];
            $leaseToken = (string) $row['lease_token'];
            $fencingToken = (int) $row['fencing_token'];
            $attempts = (int) $row['attempts'];
            $eventType = (string) $row['event_type'];

            if ($eventType !== 'ensure_project_spaces') {
                if ($this->ackPublished($db, $eventId, $leaseToken, $fencingToken)) {
                    ++$published;
                }

                continue;
            }

            $activeBudget = $budget ?? WireDeadlineBudget::start(self::DEFAULT_BUDGET_MS, $this->nowNs);
            $payload = $this->decodePayload($row['payload_jcs'] ?? '{}');
            $projectId = (string) ($row['project_id'] ?? ($payload['project_id'] ?? ''));
            $accountId = (string) ($row['account_id'] ?? '');
            $operationId = (string) ($row['operation_id'] ?? UuidV7::generate());
            $idempotencyKey = (string) ($row['idempotency_key'] ?? ('prov:'.$eventId));
            $traceparent = isset($row['traceparent']) && is_string($row['traceparent']) && $row['traceparent'] !== ''
                ? $row['traceparent']
                : null;
            $ownerUserId = isset($payload['owner_user_id']) && is_string($payload['owner_user_id']) && $payload['owner_user_id'] !== ''
                ? $payload['owner_user_id']
                : $projectId;

            /** @var list<string> $memberIds */
            $memberIds = [];
            if (isset($payload['member_user_ids']) && is_array($payload['member_user_ids'])) {
                foreach ($payload['member_user_ids'] as $mId) {
                    if (is_string($mId) && $mId !== '') {
                        $memberIds[] = $mId;
                    }
                }
            }

            /** @var list<string> $seedFolders */
            $seedFolders = [];
            if (isset($payload['seed_folders']) && is_array($payload['seed_folders'])) {
                foreach ($payload['seed_folders'] as $folder) {
                    if (is_string($folder) && $folder !== '') {
                        $seedFolders[] = $folder;
                    }
                }
            }

            try {
                $project = $this->projects->findById($projectId);
                if ($project === null) {
                    $newState = $this->markTerminalOrRetry(
                        db: $db,
                        eventId: $eventId,
                        leaseToken: $leaseToken,
                        fencingToken: $fencingToken,
                        attempts: $attempts,
                        errorCode: 'projects.project_not_found',
                        errorDetail: 'Target project missing during outbox provisioning.',
                        uncertainOutcome: false,
                    );
                    if ($newState === 'dead_letter') {
                        ++$deadLettered;
                    }

                    continue;
                }

                $ignored = $this->orchestrator->provisionWorkspace(
                    project: $project,
                    accountId: $accountId,
                    actorUserId: $ownerUserId,
                    operationId: $operationId,
                    idempotencyKey: $idempotencyKey,
                    remainingBudgetMs: $activeBudget->remainingMs(),
                    memberUserIds: $memberIds,
                    seedFolders: $seedFolders,
                    traceparent: $traceparent,
                );
                unset($ignored);

                if ($this->ackPublished($db, $eventId, $leaseToken, $fencingToken)) {
                    ++$published;
                }
            } catch (Throwable $error) {
                $errorCode = $error instanceof DomainProblem ? $error->errorCode : 'projects.outbox_dispatch_error';
                $redactedDetail = ErrorRedactor::redact($error->getMessage());
                $isUncertain = $error instanceof DomainProblem
                    && ($error->context['outcome'] ?? null) === 'unknown';

                $newState = $this->markTerminalOrRetry(
                    db: $db,
                    eventId: $eventId,
                    leaseToken: $leaseToken,
                    fencingToken: $fencingToken,
                    attempts: $attempts,
                    errorCode: $errorCode,
                    errorDetail: $redactedDetail,
                    uncertainOutcome: $isUncertain,
                    retryable: ! ($error instanceof DomainProblem) || $error->isRetryable(),
                );

                if ($newState === 'uncertain') {
                    ++$uncertain;
                } elseif ($newState === 'dead_letter') {
                    $this->safeMarkDegraded($projectId);
                    ++$deadLettered;
                } elseif ($newState === 'pending') {
                    ++$retried;
                }
            }
        }

        return [
            'expired_to_uncertain' => $expiredCount,
            'claimed' => count($claimedRows),
            'published' => $published,
            'uncertain' => $uncertain,
            'retried' => $retried,
            'dead_lettered' => $deadLettered,
        ];
    }

    private function expireStaleLeasesToUncertain(ConnectionInterface $db): int
    {
        return $db->transaction(static function (ConnectionInterface $tx): int {
            return $tx->affectingStatement(
                'UPDATE projects.outbox_events
                 SET state = \'uncertain\',
                     last_error_code = COALESCE(last_error_code, \'projects.lease_expired_uncertain\'),
                     updated_at = pg_catalog.clock_timestamp()
                 WHERE state = \'leased\'
                   AND lease_expires_at IS NOT NULL
                   AND lease_expires_at <= pg_catalog.clock_timestamp()',
            );
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function claimPendingBatch(
        ConnectionInterface $db,
        string $workerId,
        int $limit,
        int $leaseTtlSeconds,
    ): array {
        return $db->transaction(static function (ConnectionInterface $tx) use ($workerId, $limit, $leaseTtlSeconds): array {
            $leaseToken = UuidV7::generate();
            $rows = $tx->select(
                'WITH due AS (
                    SELECT id
                    FROM projects.outbox_events
                    WHERE state = \'pending\'
                      AND available_at <= pg_catalog.clock_timestamp()
                    ORDER BY available_at ASC, ordering_seq ASC, id ASC
                    LIMIT ?
                    FOR UPDATE SKIP LOCKED
                )
                UPDATE projects.outbox_events AS e
                SET state = \'leased\',
                    attempts = e.attempts + 1,
                    worker_id = ?,
                    lease_token = ?::uuid,
                    fencing_token = e.fencing_token + 1,
                    lease_expires_at = pg_catalog.clock_timestamp() + (? * INTERVAL \'1 second\'),
                    updated_at = pg_catalog.clock_timestamp()
                FROM due
                WHERE e.id = due.id
                RETURNING e.*',
                [$limit, $workerId, $leaseToken, $leaseTtlSeconds],
                false,
            );

            $claimed = [];
            foreach ($rows as $row) {
                $claimed[] = $row instanceof stdClass ? (array) $row : (is_array($row) ? $row : (array) $row);
            }

            return $claimed;
        });
    }

    private function ackPublished(
        ConnectionInterface $db,
        string $eventId,
        string $leaseToken,
        int $fencingToken,
    ): bool {
        return $db->transaction(static function (ConnectionInterface $tx) use ($eventId, $leaseToken, $fencingToken): bool {
            return $tx->affectingStatement(
                'UPDATE projects.outbox_events
                 SET state = \'published\',
                     published_at = pg_catalog.clock_timestamp(),
                     lease_token = NULL,
                     lease_expires_at = NULL,
                     updated_at = pg_catalog.clock_timestamp()
                 WHERE id = ?::uuid
                   AND state = \'leased\'
                   AND lease_token = ?::uuid
                   AND fencing_token = ?',
                [$eventId, $leaseToken, $fencingToken],
            ) > 0;
        });
    }

    private function markTerminalOrRetry(
        ConnectionInterface $db,
        string $eventId,
        string $leaseToken,
        int $fencingToken,
        int $attempts,
        string $errorCode,
        string $errorDetail,
        bool $uncertainOutcome,
        bool $retryable = false,
    ): ?string {
        $nextState = $uncertainOutcome
            ? 'uncertain'
            : ((! $retryable || $attempts >= self::MAX_ATTEMPTS) ? 'dead_letter' : 'pending');
        $backoffSeconds = $nextState === 'pending' ? min(300, 1 << min(8, max(0, $attempts - 1))) : 0;

        $affected = $db->transaction(static function (ConnectionInterface $tx) use (
            $eventId,
            $leaseToken,
            $fencingToken,
            $nextState,
            $backoffSeconds,
            $errorCode,
            $errorDetail,
        ): int {
            return $tx->affectingStatement(
                'UPDATE projects.outbox_events
                 SET state = ?,
                     lease_token = CASE WHEN ? = \'uncertain\' THEN lease_token ELSE NULL END,
                     lease_expires_at = NULL,
                     available_at = pg_catalog.clock_timestamp() + (? * INTERVAL \'1 second\'),
                     last_error_code = ?,
                     last_error_detail = ?,
                     updated_at = pg_catalog.clock_timestamp()
                 WHERE id = ?::uuid
                   AND state = \'leased\'
                   AND lease_token = ?::uuid
                   AND fencing_token = ?',
                [
                    $nextState,
                    $nextState,
                    $backoffSeconds,
                    $errorCode,
                    $errorDetail,
                    $eventId,
                    $leaseToken,
                    $fencingToken,
                ],
            );
        });

        return $affected > 0 ? $nextState : null;
    }

    private function safeMarkDegraded(string $projectId): void
    {
        if ($projectId === '') {
            return;
        }

        try {
            $this->projects->markProvisioningState($projectId, 'degraded');
        } catch (Throwable) {
            // Preserve outbox settlement if project row is locked or under legal_hold.
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decodePayload(mixed $raw): array
    {
        if (is_array($raw)) {
            /** @var array<string, mixed> $raw */
            return $raw;
        }
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                /** @var array<string, mixed> $decoded */
                return $decoded;
            }
        }

        return [];
    }
}
