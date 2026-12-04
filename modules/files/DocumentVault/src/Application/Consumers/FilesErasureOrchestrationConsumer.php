<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Consumers;

use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexChassis\Outbox\Contracts\ConsumerHandlerInterface;
use FlexCrm\Modules\DocumentVault\Application\Actions\RequestNodesErasureAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\RequestNodesErasureInput;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\IdleTxGuard;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;

/**
 * Fenced outbox consumer (`S06`) handling `core.entity.erasure_requested.v1`:
 * delegates to {@see RequestNodesErasureAction} for LegalHold quarantine (`blocked_by_legal_hold`)
 * and Phase 1 DEK crypto-shredding (`awaiting_pitr_horizon`).
 */
final readonly class FilesErasureOrchestrationConsumer implements ConsumerHandlerInterface
{
    public const string CONSUMER_NAME = 'files.erasure_orchestration';
    private const string SYSTEM_ACTOR_UUID = '00000000-0000-7000-8000-000000000001';

    public function __construct(private RequestNodesErasureAction $requestErasure) {}

    public function consumerName(): string
    {
        return self::CONSUMER_NAME;
    }

    public function handle(ConsumedDelivery $delivery): void
    {
        IdleTxGuard::assertZeroTransactions();

        $envelope = $delivery->envelope;
        if (! str_starts_with($envelope->eventType, 'core.entity.erasure_requested')) {
            return;
        }

        $payload = $envelope->payload;
        $companyId = (string) ($payload['company_id'] ?? $envelope->scopeId ?? '');
        $orchestratorRunId = (string) ($payload['erasure_request_id'] ?? $payload['orchestrator_run_id'] ?? '');
        $subjectPersonId = isset($payload['subject_person_id'])
            ? (string) $payload['subject_person_id']
            : (isset($payload['subject_dek_id']) ? (string) $payload['subject_dek_id'] : null);
        $legalBasis = (string) ($payload['legal_basis'] ?? '152fz_art21');
        $deadlineAt = (string) ($payload['deadline_at'] ?? $payload['statutory_deadline_at'] ?? '');
        /** @var list<string> $nodeIds */
        $nodeIds = is_array($payload['node_ids'] ?? null) ? array_values(array_map(strval(...), $payload['node_ids'])) : [];

        if ($companyId === '' || $orchestratorRunId === '' || $deadlineAt === '') {
            throw DocumentVaultProblems::fromCode(
                'invalid_subject_scope',
                422,
                detail: 'core.entity.erasure_requested.v1 requires company_id, erasure_request_id, and deadline_at.',
            );
        }

        $ctx = new OperationContext(
            accountId: UuidV7::fromString($envelope->accountId),
            activeCompanyId: UuidV7::fromString($companyId),
            companyMode: 'company',
            visibleCompanyIds: [$companyId],
            actorUserId: UuidV7::fromString($envelope->actorId ?? self::SYSTEM_ACTOR_UUID),
            activeRoleId: null,
            orgScopeLtree: null,
            licensedAppSlots: ['plan:base'],
            policyEpoch: 1,
            operationId: UuidV7::fromString($envelope->eventId),
            idempotencyKey: $orchestratorRunId,
            traceparent: $envelope->traceparent ?? '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01',
            deadlineMonotonicNs: (int) hrtime(true) + 10_000_000_000,
            channel: 'in_process',
        );

        $_ = $this->requestErasure->execute(
            new RequestNodesErasureInput(
                orchestratorRunId: $orchestratorRunId,
                subjectPersonId: $subjectPersonId,
                legalBasis: $legalBasis,
                statutoryDeadlineAt: $deadlineAt,
                nodeIds: $nodeIds,
            ),
            $ctx,
        );
    }
}
