<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexCrm\Modules\DocumentVault\Domain\LegalHold\LegalHoldPlacement;
use FlexCrm\Modules\DocumentVault\Domain\LegalHold\LegalHoldRepository;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Queries\DeletionHolds;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Queries\HeldTargets;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use LogicException;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Exceptions\Database\ConcurrentUpdateException;

final readonly class PgLegalHoldRepository implements LegalHoldRepository
{
    public function __construct(
        private DatabaseManager $database,
        private ?VaulterDatabase $vaulter = null,
        private ?OfficeFilesTransactionContext $transaction = null,
        private OutboxWriter $outbox = new OutboxWriter(rejectFloats: true),
        private DatabaseOptions $tables = new DatabaseOptions(),
    ) {}

    public function blocksDeletion(string $company, string $drive, array $nodes, bool $includePins = true, bool $reversibleTrash = false): bool
    {
        if ($this->vaulter === null) {
            throw new LogicException('VaulterDatabase is required for blocksDeletion().');
        }
        $db = $this->vaulter->connection();
        if ($db->getDriverName() !== 'pgsql' || $db->transactionLevel() < 1) {
            throw new LogicException('Deletion requires an active PostgreSQL transaction.');
        }

        $context = $db->selectOne(<<<'SQL'
            SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '') AS company,
                   NULLIF(pg_catalog.current_setting('vaulter.tenant_id', true), '') AS tenant,
                   coalesce(CAST(? AS uuid) = ANY(NULLIF(
                       pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[]), false) AS visible
            SQL, [$company], false);
        if ($context?->company !== $company || $context?->tenant !== $company || $context?->visible !== true) {
            throw new LogicException('Deletion requires matching transaction-local company and tenant.');
        }

        $holds = new DeletionHolds($db, $this->tables);

        return (!$reversibleTrash && $holds->blocks($company, $drive, $nodes))
            || ($includePins && $holds->protectedRevision($company, $drive, $nodes));
    }

    public function place(ScopeContext $scope, LegalHoldPlacement $hold): string
    {
        if ($this->transaction === null) {
            throw new LogicException('OfficeFilesTransactionContext is required for place().');
        }
        $id = (string) Str::uuid7();
        try {
            $this->transaction->run($this->database->connection('pgsql'), $scope, static function (Connection $db) use ($scope, $hold, $id): void {
                $db->table('files.doc_legal_holds')->insert([
                    'id' => $id,
                    'company_id' => $scope->scopeId,
                    'drive_id' => $hold->drive,
                    'target_type' => $hold->targetType,
                    'target_id' => $hold->target,
                    'basis_code' => $hold->basis,
                    'case_reference' => $hold->caseReference,
                    'reporting_year' => $hold->year,
                    'retention_years' => $hold->retentionYears,
                    'hold_until' => $hold->until?->format('Y-m-d H:i:s.uP'),
                    'placed_by_user_id' => $scope->actorId,
                ]);
            });
        } catch (QueryException $failure) {
            if (($failure->errorInfo[0] ?? null) === '55P03') {
                throw new ConcurrentUpdateException($failure);
            }
            throw $failure;
        }

        return $id;
    }

    public function verifyAndConsumeConfirmation(
        string $accountId,
        string $actorUserId,
        string $operationId,
        string $payloadDigest,
        string $confirmationToken,
        DateTimeImmutable $now,
    ): bool {
        return $this->inTenantTx(
            $accountId,
            $accountId,
            fn (Connection $tx): bool => $this->consumeConfirmationInTx(
                $tx,
                $accountId,
                $actorUserId,
                $operationId,
                $payloadDigest,
                $confirmationToken,
                $now,
            ),
            $actorUserId,
        );
    }

    public function placeHold(
        string $accountId,
        string $companyId,
        string $scopeType,
        string $scopeId,
        string $holdCategory,
        string $legalBasisCode,
        string $reason,
        string $placedByUserId,
        ?DateTimeImmutable $retainUntil = null,
        ?string $externalRef = null,
        ?string $idempotencyKey = null,
        ?string $jcsDigest = null,
        ?DateTimeImmutable $now = null,
        ?string $activeRoleId = null,
        ?string $traceparent = null,
        ?string $confirmationToken = null,
    ): array {
        $referenceNow = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));
        $resolvedDigest = $jcsDigest ?? 'jcs-sha256-v1:'.hash('sha256', json_encode([
            'account_id' => strtolower($accountId),
            'company_id' => strtolower($companyId),
            'scope_type' => $scopeType,
            'scope_id' => strtolower($scopeId),
            'hold_category' => $holdCategory,
            'legal_basis_code' => $legalBasisCode,
            'reason' => $reason,
            'retain_until' => $retainUntil?->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM),
            'external_ref' => $externalRef,
        ], JSON_THROW_ON_ERROR));

        return $this->inTenantTx($accountId, $companyId, function (Connection $tx) use (
            $accountId,
            $companyId,
            $scopeType,
            $scopeId,
            $holdCategory,
            $legalBasisCode,
            $reason,
            $placedByUserId,
            $retainUntil,
            $externalRef,
            $idempotencyKey,
            $resolvedDigest,
            $referenceNow,
            $activeRoleId,
            $traceparent,
            $confirmationToken,
        ): array {
            if ($idempotencyKey !== null) {
                $replay = ComplianceReceipts::replay(
                    $tx,
                    $accountId,
                    'files.legal_hold.place',
                    $idempotencyKey,
                    $resolvedDigest,
                    $referenceNow,
                );
                if ($replay !== null) {
                    return $replay;
                }
            }

            if ($confirmationToken !== null
                && ! $this->consumeConfirmationInTx(
                    $tx,
                    $accountId,
                    $placedByUserId,
                    'files.legal_hold.place',
                    $resolvedDigest,
                    $confirmationToken,
                    $referenceNow,
                )) {
                throw DocumentVaultProblems::fromCode(
                    'confirmation_required',
                    428,
                    detail: 'Valid unconsumed HITL confirmation ticket bound to actor and payload is required.',
                );
            }

            // Serialize with Phase 1 DEK shredding on the same target (S09 xact advisory lock)
            $tx->selectOne(
                'SELECT pg_catalog.pg_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))',
                ['files:erasure_hold:'.strtolower($accountId).':'.strtolower($scopeId)],
                false,
            );

            if ((new DeletionHolds($tx, $this->tables))->alreadyErased($accountId, $scopeId)) {
                throw DocumentVaultProblems::fromCode(
                    'target_already_erased',
                    410,
                    detail: 'Cannot place legal hold on an already crypto-shredded or purged target.',
                );
            }

            $id = (string) Str::uuid7();
            $row = $tx->selectOne(
                <<<'SQL'
                INSERT INTO files.legal_holds (
                    id, account_id, company_id, scope_type, scope_id,
                    hold_category, legal_basis_code, reason, external_ref,
                    status, placed_by_user_id, retain_until
                ) VALUES (
                    ?::uuid, ?::uuid, ?::uuid, ?, ?::uuid,
                    ?, ?, ?, ?,
                    'active', ?::uuid, ?::timestamptz
                )
                RETURNING id, account_id, company_id, scope_type, scope_id,
                          hold_category, legal_basis_code, reason, external_ref,
                          status, placed_by_user_id, placed_at, retain_until
                SQL,
                [
                    $id,
                    $accountId,
                    $companyId,
                    $scopeType,
                    $scopeId,
                    $holdCategory,
                    $legalBasisCode,
                    $reason,
                    $externalRef,
                    $placedByUserId,
                    $retainUntil?->format('Y-m-d H:i:s.uP'),
                ],
                false,
            );

            $result = (array) $row;

            $this->publishOutboxEvent(
                tx: $tx,
                eventType: 'files.legal_hold.placed.v1',
                accountId: $accountId,
                companyId: $companyId,
                holdId: $id,
                actorUserId: $placedByUserId,
                activeRoleId: $activeRoleId,
                traceparent: $traceparent,
                orderingSeq: 1,
                revision: 1,
                occurredAt: $referenceNow,
                payload: [
                    'legal_hold_id' => $id,
                    'account_id' => $accountId,
                    'company_id' => $companyId,
                    'scope_type' => $scopeType,
                    'scope_id' => $scopeId,
                    'hold_category' => $holdCategory,
                    'legal_basis_code' => $legalBasisCode,
                    'retain_until' => $retainUntil?->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM),
                    'placed_by_user_id' => $placedByUserId,
                ],
                consumers: ['events_audit', 'crm', 'files'],
            );

            if ($idempotencyKey !== null) {
                ComplianceReceipts::store(
                    $tx,
                    $accountId,
                    'files.legal_hold.place',
                    $idempotencyKey,
                    $resolvedDigest,
                    $result,
                    $referenceNow->modify('+7 days'),
                );
            }

            return $result;
        }, $placedByUserId);
    }

    public function evaluateBatch(string $accountId, string $companyId, array $targets): array
    {
        if ($targets === []) {
            return [];
        }

        return $this->inTenantTx($accountId, $companyId,
            fn (Connection $tx): array => (new HeldTargets($tx, $this->tables))->evaluate($accountId, $companyId, $targets));
    }

    public function findHoldById(string $accountId, string $companyId, string $holdId): ?array
    {
        $row = $this->inTenantTx($accountId, $companyId, static fn (Connection $tx) => $tx->table('files.legal_holds')
            ->useWritePdo()->where(['account_id' => $accountId, 'company_id' => $companyId, 'id' => $holdId])
            ->first([
                'id', 'account_id', 'company_id', 'scope_type', 'scope_id', 'hold_category', 'legal_basis_code',
                'reason', 'external_ref', 'status', 'placed_by_user_id', 'placed_at', 'retain_until',
                'released_by_user_id', 'dual_control_approver_id', 'release_reason', 'released_at',
            ]));

        return $row !== null ? (array) $row : null;
    }

    public function releaseHold(
        string $accountId,
        string $companyId,
        string $holdId,
        string $releasedByUserId,
        string $dualControlApproverId,
        string $releaseReason,
        ?string $idempotencyKey = null,
        ?string $jcsDigest = null,
        ?DateTimeImmutable $now = null,
        ?string $activeRoleId = null,
        ?string $traceparent = null,
        ?string $confirmationToken = null,
    ): array {
        $referenceNow = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));
        $resolvedDigest = $jcsDigest ?? 'jcs-sha256-v1:'.hash('sha256', json_encode([
            'account_id' => strtolower($accountId),
            'hold_id' => strtolower($holdId),
            'dual_control_approver_id' => strtolower($dualControlApproverId),
            'release_reason' => $releaseReason,
        ], JSON_THROW_ON_ERROR));

        try {
            return $this->inTenantTx($accountId, $companyId, function (Connection $tx) use (
                $accountId,
                $companyId,
                $holdId,
                $releasedByUserId,
                $dualControlApproverId,
                $releaseReason,
                $idempotencyKey,
                $resolvedDigest,
                $referenceNow,
                $activeRoleId,
                $traceparent,
                $confirmationToken,
            ): array {
                if ($idempotencyKey !== null) {
                    $replay = ComplianceReceipts::replay(
                        $tx,
                        $accountId,
                        'files.legal_hold.release',
                        $idempotencyKey,
                        $resolvedDigest,
                        $referenceNow,
                    );
                    if ($replay !== null) {
                        return $replay;
                    }
                }

                if ($confirmationToken !== null
                    && ! $this->consumeConfirmationInTx(
                        $tx,
                        $accountId,
                        $releasedByUserId,
                        'files.legal_hold.release',
                        $resolvedDigest,
                        $confirmationToken,
                        $referenceNow,
                    )) {
                    throw DocumentVaultProblems::fromCode(
                        'confirmation_required',
                        428,
                        detail: 'Valid unconsumed HITL confirmation ticket bound to actor and payload is required.',
                    );
                }

                $existing = $tx->table('files.legal_holds')
                    ->where(['account_id' => $accountId, 'company_id' => $companyId, 'id' => $holdId])
                    ->lockForUpdate()->first(['id', 'placed_by_user_id', 'status']);

                if ($existing === null) {
                    throw DocumentVaultProblems::fromCode('legal_hold_not_found', 404, detail: 'Legal hold not found.');
                }

                if ((string) $existing->status !== 'active') {
                    throw DocumentVaultProblems::fromCode('legal_hold_not_active', 409, detail: 'Legal hold is already released or expired.');
                }

                if (strcasecmp((string) $existing->placed_by_user_id, $releasedByUserId) === 0
                    || strcasecmp($dualControlApproverId, $releasedByUserId) === 0) {
                    throw DocumentVaultProblems::fromCode(
                        'sod_violation',
                        403,
                        detail: '4-eyes SoD violation: releaser must differ from placer and dual-control approver.',
                    );
                }

                $updated = $tx->selectOne(
                    <<<'SQL'
                    UPDATE files.legal_holds
                    SET status = 'released',
                        released_by_user_id = ?::uuid,
                        dual_control_approver_id = ?::uuid,
                        release_reason = ?,
                        released_at = clock_timestamp()
                    WHERE account_id = ?::uuid
                      AND company_id = ?::uuid
                      AND id = ?::uuid
                      AND status = 'active'
                    RETURNING id, account_id, company_id, scope_type, scope_id,
                              hold_category, legal_basis_code, status,
                              placed_by_user_id, released_by_user_id, dual_control_approver_id,
                              release_reason, released_at
                    SQL,
                    [$releasedByUserId, $dualControlApproverId, $releaseReason, $accountId, $companyId, $holdId],
                    false,
                );

                $result = (array) $updated;

                $this->publishOutboxEvent(
                    tx: $tx,
                    eventType: 'files.legal_hold.released.v1',
                    accountId: $accountId,
                    companyId: $companyId,
                    holdId: $holdId,
                    actorUserId: $releasedByUserId,
                    activeRoleId: $activeRoleId,
                    traceparent: $traceparent,
                    orderingSeq: 2,
                    revision: 2,
                    occurredAt: $referenceNow,
                    payload: [
                        'legal_hold_id' => $holdId,
                        'account_id' => $accountId,
                        'company_id' => $companyId,
                        'scope_type' => (string) $result['scope_type'],
                        'scope_id' => (string) $result['scope_id'],
                        'released_by_user_id' => $releasedByUserId,
                        'dual_control_approver_id' => $dualControlApproverId,
                        'released_at' => (string) $result['released_at'],
                    ],
                    consumers: ['files.legal_hold_released_reeval', 'events_audit', 'crm'],
                );

                if ($idempotencyKey !== null) {
                    ComplianceReceipts::store(
                        $tx,
                        $accountId,
                        'files.legal_hold.release',
                        $idempotencyKey,
                        $resolvedDigest,
                        $result,
                        $referenceNow->modify('+24 hours'),
                    );
                }

                return $result;
            }, $releasedByUserId);
        } catch (QueryException $failure) {
            if (($failure->errorInfo[0] ?? null) === '23514') {
                throw DocumentVaultProblems::fromCode('sod_violation', 403, detail: 'Database SoD constraint rejected legal hold release.');
            }
            throw $failure;
        }
    }

    /**
     * @template T
     * @param callable(Connection): T $work
     * @return T
     */
    private function inTenantTx(string $accountId, string $companyId, callable $work, ?string $actorId = null): mixed
    {
        return (new ComplianceTransaction($this->database))->run($accountId, $companyId, $work, $actorId);
    }

    private function consumeConfirmationInTx(
        Connection $tx,
        string $accountId,
        string $actorUserId,
        string $operationId,
        string $payloadDigest,
        string $confirmationToken,
        DateTimeImmutable $now,
    ): bool {
        if (preg_match('/\Aat1:[A-Za-z0-9_.-]{8,256}\z/', $confirmationToken) !== 1) {
            return false;
        }

        return $tx->table('files.hitl_confirmation_tickets')->where([
            'account_id' => $accountId,
            'ticket_hash' => hash('sha256', $confirmationToken),
            'actor_user_id' => $actorUserId,
            'operation_id' => $operationId,
            'payload_digest' => $payloadDigest,
        ])->whereNull('consumed_at')
            ->whereRaw('expires_at > greatest(pg_catalog.now(), ?::timestamptz)', [$now->format('Y-m-d H:i:s.uP')])
            ->update(['consumed_at' => $tx->raw('pg_catalog.clock_timestamp()')]) === 1;
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<string> $consumers
     */
    private function publishOutboxEvent(
        Connection $tx,
        string $eventType,
        string $accountId,
        string $companyId,
        string $holdId,
        string $actorUserId,
        ?string $activeRoleId,
        ?string $traceparent,
        int $orderingSeq,
        int $revision,
        DateTimeImmutable $occurredAt,
        array $payload,
        array $consumers,
    ): void {
        $hasHumanIdentity = $activeRoleId !== null && $traceparent !== null;
        $envelope = $this->outbox->buildEnvelope(
            eventId: (string) Str::uuid7(),
            eventType: $eventType,
            producerCell: 'files',
            routingScope: 'intra_account',
            accountId: $accountId,
            scopeId: $companyId,
            originScopeType: 'entity',
            originScopeId: $holdId,
            actorType: $hasHumanIdentity ? 'human' : 'system',
            actorId: $hasHumanIdentity ? $actorUserId : null,
            activeRoleId: $hasHumanIdentity ? $activeRoleId : null,
            orderingKey: 'files:legal_hold:'.$holdId,
            orderingSeq: $orderingSeq,
            revision: $revision,
            traceparent: $traceparent,
            payload: $payload,
            occurredAt: $occurredAt,
        );

        if ($this->outbox->write($tx, $envelope, $consumers)->eventId !== $envelope->eventId) {
            throw new LogicException(sprintf('Outbox receipt mismatch for legal hold event "%s".', $eventType));
        }
    }
}
