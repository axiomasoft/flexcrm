<?php

declare(strict_types=1);

namespace App\Operations;

use DateTimeImmutable;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Json\JcsDigest;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use Illuminate\Database\QueryException;
use LogicException;

/** All statements use the current verified write connection, including replay. */
final readonly class CrmOperationIntentRepository
{
    public function __construct(
        private ScopedDatabasePort $database,
        private JcsCanonicalizer $jcs,
        private bool $enqueueEnabled = true,
    ) {}

    /**
     * The owner supplies normalized input before randomized sealing. The optional
     * owner write runs once, under the same key lock, before the intent insert.
     * A nested caller must roll its entire command back before replaying a winner.
     *
     * @param null|callable(): void $writeSubject
     */
    public function enqueue(
        CrmOperationIntentHandler $handler,
        string $subjectId,
        string $key,
        array $input,
        array $snapshot,
        ?DateTimeImmutable $scheduledAt = null,
        ?callable $writeSubject = null,
    ): array {
        $digest = $this->digest($input);
        $nested = $this->database->isActive();
        $race = new DomainProblem(ProblemCategory::Conflict, 'crm.command_in_progress', 'Retry the whole command.', retryable: true);
        try {
            return $this->database->run(function () use ($handler, $subjectId, $key, $digest, $snapshot, $scheduledAt, $writeSubject, $nested, $race): array {
                $scope = $this->scope();
                // Serialize with the SQL entry point before either replay or local effects.
                $locked = $this->database->connection()->scalar(<<<'SQL'
                    SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(
                        'crm.operation_intent:' || ?::uuid::text || ':' || ?::uuid::text || ':' || ?::text || ':' || ?::text, 6111))
                    SQL, [$scope->accountId, $scope->scopeId, $handler->kind(), $key], false);
                if ($locked !== true) {
                    throw $race;
                }
                $saved = $this->replayInTransaction($handler, $key, $digest);
                if ($saved !== null) {
                    return $nested ? throw $race : $saved;
                }
                if (!$this->enqueueEnabled) {
                    throw new DomainProblem(ProblemCategory::Unavailable, 'crm.enqueue_disabled', 'CRM enqueue is disabled.');
                }
                $handler->authorize($scope, $scope->actorId, $subjectId, 'enqueue');
                if ($writeSubject !== null) {
                    $writeSubject();
                }
                try {
                    $result = $this->call('SELECT * FROM crm.enqueue_operation_intent_v1(?,?,?,?,?,?,?,?,?,?)', $handler, [
                        $subjectId, $key, $digest, $this->jcs->canonicalizeValue((object) $snapshot, zeroFloat: true),
                        $scheduledAt?->format('Y-m-d H:i:s.uP'),
                    ]);
                } catch (QueryException $error) {
                    if ($error->getCode() === '55P03') {
                        throw $race;
                    }
                    throw self::isPayloadConflict($error) ? self::conflict() : $error;
                }

                return $result + ['subject_id' => $subjectId];
            });
        } catch (DomainProblem $failure) {
            if ($failure !== $race || $nested || $this->database->isActive()) {
                throw $failure;
            }

            return $this->replay($handler, $key, $input) ?? throw $failure;
        }
    }

    private static function isPayloadConflict(QueryException $error): bool
    {
        return $error->getCode() === 'P0001'
            && str_contains($error->errorInfo[2] ?? '', 'idempotency_payload_mismatch');
    }

    public function replay(CrmOperationIntentHandler $handler, string $key, array $input): ?array
    {
        $digest = $this->digest($input);

        return $this->database->run(fn () => $this->replayInTransaction($handler, $key, $digest));
    }

    public function read(CrmOperationIntentHandler $handler, string $operationId): ?array
    {
        return $this->database->run(function () use ($handler, $operationId): ?array {
            $saved = $this->call('SELECT * FROM crm.read_operation_intent_v1(?,?,?,?,?,?)', $handler, [$operationId]);
            if ($saved !== null) {
                $scope = $this->scope();
                $handler->authorize($scope, $scope->actorId, $saved['subject_id'], 'read');
            }

            return $saved;
        });
    }

    private function replayInTransaction(CrmOperationIntentHandler $handler, string $key, string $digest): ?array
    {
        try {
            $saved = $this->call('SELECT * FROM crm.replay_operation_intent_v1(?,?,?,?,?,?,?)', $handler, [$key, $digest]);
        } catch (QueryException $error) {
            throw self::isPayloadConflict($error) ? self::conflict() : $error;
        }
        if ($saved !== null) {
            $scope = $this->scope();
            $handler->authorize($scope, $scope->actorId, $saved['subject_id'], 'replay');
        }

        return $saved;
    }

    private function digest(array $input): string
    {
        return JcsDigest::ofCanonical($this->jcs->canonicalizeValue((object) $input, zeroFloat: true))->value;
    }

    private static function conflict(): DomainProblem
    {
        return new DomainProblem(ProblemCategory::Conflict, 'crm.idempotency_conflict', 'Operation key already used.');
    }

    /** @internal Called only by the dispatcher in a single verified worker transaction. */
    public function claim(CrmOperationIntentHandler $handler, string $mode, int $ttl): ?array
    {
        $this->setReconciliationLimit($handler);
        $lease = $this->call(<<<'SQL'
            SELECT i.*, floor(extract(epoch FROM (i.lease_until - pg_catalog.clock_timestamp())) * 1000000000)::bigint AS remaining_ns
            FROM crm.claim_operation_intents_v1(?,?,?,?,1,?,?,?) i
            SQL, $handler, [$mode, $ttl]);
        if ($lease !== null) {
            $lease['payload'] = json_decode($lease['payload'], true, flags: JSON_THROW_ON_ERROR);
        }

        return $lease;
    }

    /** @internal */
    public function recover(CrmOperationIntentHandler $handler): int
    {
        $this->setReconciliationLimit($handler);
        return (int) $this->call('SELECT crm.recover_operation_intents_v1(?,?,?,100,?,?) AS recovered', $handler, [])['recovered'];
    }

    /** @internal */
    public function settle(CrmOperationIntentHandler $handler, array $lease, array $outcome): bool
    {
        $this->setReconciliationLimit($handler);
        return $this->call('SELECT crm.settle_operation_intent_v1(?,?,?,?,?,?,?,?,?,?,?,?,?,?) AS applied', $handler, [
            $lease['operation_id'], $lease['state'], $lease['lease_token'], $lease['fencing_token'],
            $outcome['state'], $outcome['result_ref'] ?? null, $outcome['receipt_digest'] ?? null,
            $outcome['error_code'] ?? null, $outcome['retry_delay_seconds'] ?? null,
        ])['applied'] === true;
    }

    private function setReconciliationLimit(CrmOperationIntentHandler $handler): void
    {
        $this->scope();
        $this->database->connection()->scalar(
            "SELECT pg_catalog.set_config('flexcrm.crm_reconciliation_limit', ?, true)",
            [(string) $handler->maxReconciliationAttempts()], false,
        );
    }

    public function scope(): ScopeContext
    {
        $scope = $this->database->scope();
        if (!$this->database->isActive() || $scope->scopeMode !== ScopeMode::Scoped
            || $scope->scopeId === null || $scope->actorId === null || $scope->visibleScopeIds !== [$scope->scopeId]
            || $scope->binding?->resourceRef !== 'account:'.$scope->accountId || $scope->binding->recoveryGeneration === null) {
            throw new LogicException('A verified single-company CRM transaction is required.');
        }

        return $scope;
    }

    private function call(string $sql, CrmOperationIntentHandler $handler, array $arguments): ?array
    {
        $scope = $this->scope();
        $row = $this->database->connection()->selectOne($sql, [
            $scope->accountId, $scope->scopeId, $handler->kind(), ...$arguments,
            $scope->incarnation, $scope->binding->recoveryGeneration,
        ], false);

        return $row === null ? null : (array) $row;
    }
}
