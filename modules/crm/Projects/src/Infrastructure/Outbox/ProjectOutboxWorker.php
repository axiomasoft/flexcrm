<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Infrastructure\Outbox;

use Closure;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\Database\ExternalIoGuard;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Database\TransactionState;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Json\JcsDigest;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Outbox\Writer\OutboxIoInTransactionException;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexCrm\Modules\Projects\Application\Services\AclEpochDeltaPublisher;
use FlexCrm\Modules\Projects\Application\Services\ProjectProvisioningOrchestrator;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectRepository;
use FlexCrm\Modules\Projects\Infrastructure\Repositories\ProjectWorkspaceRepository;
use FlexCrm\Modules\Projects\Infrastructure\Wire\ProjectsWireAdmission;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use Throwable;

final readonly class ProjectOutboxWorker
{
    public const int MAX_ATTEMPTS = 12;
    public const int DEFAULT_LEASE_TTL_SECONDS = 30;
    public const int DEFAULT_BUDGET_MS = 3000;

    public function __construct(
        private ProjectProvisioningOrchestrator $orchestrator,
        private ProjectRepository $projects,
        private ?Closure $nowNs = null,
        private ?ScopedDatabasePort $scope = null,
        private ?ProjectWorkspaceRepository $workspace = null,
        private ?ProjectsWireAdmission $wire = null,
        private ?AclEpochDeltaPublisher $publisher = null,
        private ?StateMachineSqlGuard $stateGuard = null,
    ) {}

    private function transaction(ConnectionInterface $db, Closure $work): mixed
    {
        if ($this->scope === null) {
            return $db->transaction($work);
        }

        return $this->scope->run(function () use ($db, $work) {
            if ($this->scope->connection() !== $db) {
                throw new InvalidArgumentException('Outbox connection differs from the verified tenant connection.');
            }

            return ($this->stateGuard ?? throw self::stale())->runGuarded(
                'projects.outbox', ['projects.outbox_events'], fn () => $work($db), $db,
            );
        });
    }

    #[\NoDiscard]
    public function processBatch(
        ConnectionInterface $db,
        string $workerId,
        int $limit = 10,
        int $leaseTtlSeconds = self::DEFAULT_LEASE_TTL_SECONDS,
        ?WireDeadlineBudget $budget = null,
        ?string $onlyEvent = null,
    ): array {
        if (trim($workerId) === '' || $limit < 1 || $leaseTtlSeconds < 1) {
            throw new InvalidArgumentException('Invalid project lease parameters.');
        }
        if (TransactionState::isOpen($db)) {
            throw new OutboxIoInTransactionException('Workspace dispatch must start outside a transaction.');
        }

        [$expired, $rows] = $this->transaction($db, function ($tx) use ($onlyEvent, $workerId, $limit, $leaseTtlSeconds) {
            $expired = $tx->affectingStatement(<<<'SQL'
                UPDATE projects.outbox_events SET state = 'uncertain', last_error_code = 'projects.lease_expired_uncertain',
                    available_at = clock_timestamp() + interval '1 second', updated_at = clock_timestamp()
                WHERE id IN (SELECT id FROM projects.outbox_events WHERE state = 'leased' AND lease_expires_at <= clock_timestamp()
                    AND account_id = current_setting('flexcrm.account_id')::uuid
                    AND company_id = current_setting('flexcrm.company_id')::uuid
                    AND (?::uuid IS NULL OR id = ?::uuid) LIMIT ? FOR UPDATE SKIP LOCKED)
                SQL, [$onlyEvent, $onlyEvent, $limit]);
            // Reconcile unknown effects only for owner operations with persisted child IDs and stable K.
            $rows = $tx->select(<<<'SQL'
                WITH due AS (
                    SELECT id FROM projects.outbox_events
                    WHERE event_type IN ('ensure_project_spaces', 'project_write_fence', 'projects.workspace.changed.v1')
                      AND (state = 'pending' OR (state = 'uncertain' AND (
                          event_type = 'projects.workspace.changed.v1'
                          OR (attempts < ? AND payload_jcs->'children' IS NOT NULL))))
                      AND (?::uuid IS NULL OR id = ?::uuid) AND available_at <= clock_timestamp()
                      AND account_id = current_setting('flexcrm.account_id')::uuid
                      AND company_id = current_setting('flexcrm.company_id')::uuid
                      AND (current_user = 'crm_core_worker' OR payload_jcs->>'actor_id' = current_setting('flexcrm.actor_id', true))
                    ORDER BY available_at, ordering_seq, id LIMIT ? FOR UPDATE SKIP LOCKED
                )
                UPDATE projects.outbox_events AS e SET state = 'leased', attempts = e.attempts + 1,
                    worker_id = ?, lease_token = ?::uuid, fencing_token = e.fencing_token + 1,
                    lease_expires_at = clock_timestamp() + (? * interval '1 second'), updated_at = clock_timestamp()
                FROM due WHERE e.id = due.id RETURNING e.*
                SQL, [self::MAX_ATTEMPTS, $onlyEvent, $onlyEvent, $limit, $workerId, UuidV7::generate(), $leaseTtlSeconds], false);

            return [$expired, $rows];
        });
        $stats = ['expired_to_uncertain' => $expired, 'claimed' => count($rows), 'published' => 0,
            'uncertain' => 0, 'retried' => 0, 'dead_lettered' => 0];
        foreach ($rows as $event) {
            $active = $budget ?? WireDeadlineBudget::start(self::DEFAULT_BUDGET_MS, $this->nowNs);
            $payload = json_decode($event->payload_jcs, true, flags: JSON_THROW_ON_ERROR);
            try {
                $canonical = (new JcsCanonicalizer())->canonicalize($event->payload_jcs, true);
                if (!hash_equals($event->payload_digest, JcsDigest::ofCanonical($canonical)->value)) {
                    throw self::stale();
                }
                $receipts = $this->dispatch($db, $event, $payload, $active);
                $this->settle($db, $event, $payload, $receipts, $active);
                ++$stats['published'];
            } catch (Throwable $error) {
                $known = $error instanceof DomainProblem && ($error->context['outcome'] ?? null) === 'not_applied';
                $state = match (true) {
                    !$known => 'uncertain',
                    !$error->isRetryable() => 'dead_letter',
                    $event->attempts >= self::MAX_ATTEMPTS => 'uncertain',
                    default => 'pending',
                };
                $affected = $this->transaction($db, function ($tx) use ($event, $state, $error, $payload) {
                    $count = $this->lease($tx, $event)->update([
                        'state' => $state, 'lease_token' => $state === 'uncertain' ? $event->lease_token : null,
                        'lease_expires_at' => null, 'updated_at' => $tx->raw('clock_timestamp()'),
                        'available_at' => $tx->raw("clock_timestamp() + least(300, power(2, least(8, attempts - 1))) * interval '1 second'"),
                        'last_error_code' => $error instanceof DomainProblem ? $error->errorCode : 'projects.dispatch_uncertain',
                        'last_error_detail' => $error instanceof DomainProblem && is_string($error->context['owner_error'] ?? null)
                            && preg_match('/\A[a-zA-Z0-9_.-]{1,128}\z/', $error->context['owner_error']) === 1
                            ? $error->context['owner_error'] : null,
                    ]);
                    if ($count && $event->event_type === 'ensure_project_spaces' && $state !== 'pending') {
                        $tx->table('projects.projects')->where(['company_id' => $event->company_id, 'id' => $event->project_id,
                            'version' => $payload['version'], 'provisioning_state' => 'provisioning'])->update(['provisioning_state' => 'degraded']);
                    }

                    return $count;
                });
                if ($affected) {
                    ++$stats[match ($state) {'uncertain' => 'uncertain', 'pending' => 'retried', default => 'dead_lettered'}];
                }
            }
        }

        return $stats;
    }

    private function dispatch(ConnectionInterface $db, object $event, array $payload, WireDeadlineBudget $budget): array
    {
        ExternalIoGuard::assertOutsideTransaction($db, 'projects.dispatch');
        if ($event->event_type === 'projects.workspace.changed.v1') {
            if (!$this->publisher || !$this->transaction($db, fn ($tx) => $this->lease($tx, $event)->exists())
                || !$budget->remainingMs()) {
                throw self::stale();
            }
            $this->publisher->workspaceChanged($event->account_id, $event->company_id, $event->project_id, $event->operation_id,
                $payload['next_epoch'] ?? $payload['acl_epoch'], $payload['version']);

            return [];
        }
        if (!in_array($event->event_type, ['ensure_project_spaces', 'project_write_fence'], true)) {
            return [];
        }
        $project = $this->transaction($db, fn () => $this->projects->findById($event->project_id));
        if (!$project || $project->companyId !== $event->company_id || $project->id !== ($payload['project_id'] ?? null)
            || $project->version !== ($payload['version'] ?? null) || $project->aclEpoch !== ($payload['acl_epoch'] ?? null)
            || $project->status !== ($payload['status'] ?? 'active') || !$budget->remainingMs()) {
            throw self::stale();
        }
        foreach (['files', 'messenger', 'feed'] as $cell) {
            if (!UuidV7::isValid($payload['children'][$cell] ?? '')) {
                throw self::stale();
            }
        }
        if ($event->event_type === 'project_write_fence') {
            return $this->wire?->fence($event, $payload, $budget) ?? throw self::stale();
        }
        if (!in_array($project->provisioningState, ['provisioning', 'degraded'], true)) {
            throw self::stale();
        }

        return $this->orchestrator->provisionWorkspace($project, $event->account_id, $payload['actor_id'],
            $event->operation_id, $event->idempotency_key, $budget->remainingMs(), $payload['member_user_ids'],
            $payload['seed_folders'] ?? [], $event->traceparent, $payload['children'], $event);
    }

    private function lease(ConnectionInterface $db, object $event): \Illuminate\Database\Query\Builder
    {
        return $db->table('projects.outbox_events')->where([
            'id' => $event->id, 'company_id' => $event->company_id, 'account_id' => $event->account_id,
            'project_id' => $event->project_id, 'operation_id' => $event->operation_id, 'payload_digest' => $event->payload_digest,
            'state' => 'leased', 'lease_token' => $event->lease_token, 'fencing_token' => $event->fencing_token,
        ])->whereRaw('lease_expires_at > clock_timestamp()');
    }

    private function settle(ConnectionInterface $db, object $event, array $payload, array $receipts, WireDeadlineBudget $budget): void
    {
        $this->transaction($db, function ($tx) use ($event, $payload, $receipts, $budget): void {
            if (!$this->lease($tx, $event)->lock('FOR UPDATE NOWAIT')->first()) {
                throw self::stale();
            }
            if ($event->event_type === 'ensure_project_spaces') {
                $row = $tx->table('projects.projects')->where([
                    'id' => $event->project_id, 'company_id' => $event->company_id, 'version' => $payload['version'],
                    'acl_epoch' => $payload['acl_epoch'], 'status' => $payload['status'] ?? 'active',
                ])->whereIn('provisioning_state', ['provisioning', 'degraded']);
                if (!(clone $row)->lock('FOR UPDATE NOWAIT')->first() || $receipts['project_id'] !== $event->project_id
                    || ProjectWorkspaceRepository::pending($tx, $event->company_id, $event->project_id)
                    || $row->update(['drive_id' => $receipts['drive']['drive_id'], 'chat_space_id' => $receipts['chat']['space_id'],
                        'feed_group_id' => $receipts['feed']['group_id'], 'provisioning_state' => 'ready',
                        'updated_at' => $tx->raw('clock_timestamp()')]) !== 1) {
                    throw self::stale();
                }
            } elseif ($event->event_type === 'project_write_fence') {
                if (!$this->workspace || count($receipts) !== 3) {
                    throw self::stale();
                }
                $this->workspace->finishFence($tx, $event, $payload);
            }
            $changes = [];
            if ($receipts) {
                $payload['receipts'] = $receipts;
                $canonical = (new JcsCanonicalizer())->canonicalizeValue($payload, true);
                $changes = ['payload_jcs' => $canonical, 'payload_digest' => JcsDigest::ofCanonical($canonical)->value];
            }
            // Final CAS after all local writes. An expired or replaced lease rolls back the entire TX2.
            if (!$budget->remainingMs() || $this->lease($tx, $event)->update($changes + [
                'state' => 'published', 'published_at' => $tx->raw('clock_timestamp()'),
                'lease_token' => null, 'lease_expires_at' => null, 'last_error_code' => null, 'last_error_detail' => null,
                'updated_at' => $tx->raw('clock_timestamp()'),
            ]) !== 1) {
                throw self::stale();
            }
        });
    }

    private static function stale(): DomainProblem
    {
        return new DomainProblem(ProblemCategory::Conflict, 'projects.stale_dispatch', 'Workspace delivery requires reconciliation.',
            context: ['outcome' => 'unknown']);
    }
}
