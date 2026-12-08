<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Actions;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Json\JcsDigest;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\ErasureJobRepository;
use FlexCrm\Modules\DocumentVault\Domain\Guards\FlexCrmSubjectEnumerator;
use FlexCrm\Modules\DocumentVault\Domain\LegalHold\LegalHoldRepository;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use Throwable;

/**
 * Initiates 152-FZ Art. 21 data subject erasure (`Wire #12`, `files.nodes.request_erasure`):
 * evaluates active 402-FZ LegalHolds, quarantines held targets (`blocked_by_legal_hold`,
 * hidden from search/AI), and runs Phase 1 DEK crypto-shredding (`dek_wrapped = NULL`,
 * `dek_shred_lsn`, `awaiting_pitr_horizon`) in 1 PG TX (`<= 10 ms`).
 */
#[Operation(
    id: 'files.nodes.request_erasure',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_30D,
    hitl: HitlPolicy::NONE,
    summary: 'Evaluate LegalHolds and perform Phase 1 DEK crypto-shredding for 152-FZ erasure.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/files/erasure-jobs')]
#[ExposeWire(
    path: '/internal/v1/files/nodes/request-erasure',
    allowedCallers: ['central', 'crm', 'messenger', 'feed'],
    mutation: true,
)]
#[RequiresPermission('compliance.erasure.execute')]
#[RequiresEntitlement(appSlot: 'plan:base')]
final readonly class RequestNodesErasureAction
{
    public const int DEFAULT_PITR_HORIZON_HOURS = 168;
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    public function __construct(
        private ErasureJobRepository $erasureJobs,
        private LegalHoldRepository $holds,
        private FlexCrmSubjectEnumerator $subjectEnumerator,
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
    ) {}

    #[\NoDiscard]
    public function execute(
        RequestNodesErasureInput $input,
        OperationContext $ctx,
        ?DateTimeImmutable $now = null,
    ): RequestNodesErasureOutput {
        if (preg_match(self::UUID_PATTERN, $input->orchestratorRunId) !== 1 || trim($input->legalBasis) === '') {
            throw DocumentVaultProblems::fromCode(
                'invalid_subject_scope',
                422,
                detail: 'Valid orchestratorRunId UUID and legalBasis are required.',
            );
        }

        if ($input->subjectPersonId === null && $input->nodeIds === []) {
            throw DocumentVaultProblems::fromCode(
                'invalid_subject_scope',
                422,
                detail: 'Either subjectPersonId or non-empty nodeIds must be specified.',
            );
        }

        if ($input->subjectPersonId !== null && preg_match(self::UUID_PATTERN, $input->subjectPersonId) !== 1) {
            throw DocumentVaultProblems::fromCode(
                'invalid_subject_scope',
                422,
                detail: 'subjectPersonId must be a valid UUID.',
            );
        }

        foreach ($input->nodeIds as $nodeId) {
            if (preg_match(self::UUID_PATTERN, $nodeId) !== 1) {
                throw DocumentVaultProblems::fromCode(
                    'invalid_subject_scope',
                    422,
                    detail: 'Every nodeId must be a valid UUID.',
                );
            }
        }

        $deadlineAt = $this->parseDateTime($input->statutoryDeadlineAt);
        $accountId = $ctx->accountId->value;
        $companyId = $ctx->activeCompanyId?->value ?? throw DocumentVaultProblems::fromCode('scope_required', 403);
        $referenceNow = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));
        $pitrHorizonHours = max(1, $input->pitrHorizonHours ?? self::DEFAULT_PITR_HORIZON_HOURS);

        $normalizedNodeIds = array_values(array_unique(array_map(strtolower(...), $input->nodeIds)));
        sort($normalizedNodeIds, SORT_STRING);

        $jcsDigest = JcsDigest::ofCanonical($this->jcs->canonicalizeValue([
            'account_id' => strtolower($accountId),
            'orchestrator_run_id' => strtolower($input->orchestratorRunId),
            'subject_person_id' => $input->subjectPersonId !== null ? strtolower($input->subjectPersonId) : null,
            'legal_basis' => trim($input->legalBasis),
            'statutory_deadline_at' => $deadlineAt->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM),
            'node_ids' => $normalizedNodeIds,
            'pitr_horizon_hours' => $pitrHorizonHours,
        ]))->value;

        // 1 atomic PG TX (<= 10 ms): JCS 30d idempotency check, target enumeration,
        // per-company LegalHold evaluation, job creation, and Phase 1 DEK crypto-shredding.
        $updatedJob = $this->erasureJobs->executePhase1Atomically(
            accountId: $accountId,
            defaultCompanyId: $companyId,
            actorUserId: $ctx->actorUserId->value,
            orchestratorRunId: strtolower($input->orchestratorRunId),
            subjectPersonId: $input->subjectPersonId !== null ? strtolower($input->subjectPersonId) : null,
            explicitNodeIds: $normalizedNodeIds,
            legalBasis: trim($input->legalBasis),
            statutoryDeadlineAt: $deadlineAt,
            pitrHorizonHours: $pitrHorizonHours,
            jcsDigest: $jcsDigest,
            idempotencyKey: $ctx->idempotencyKey,
            now: $referenceNow,
            enumerateSubjectTargets: fn (string $accId, string $subjId): array
                => $this->subjectEnumerator->enumerateDataSubjectTargets($accId, $subjId, $this->erasureJobs),
            evaluateCompanyHolds: fn (string $accId, string $targetCompanyId, array $companyEvalTargets): array
                => $this->holds->evaluateBatch($accId, $targetCompanyId, $companyEvalTargets),
        );

        return $this->outputFromJob($updatedJob, $jcsDigest);
    }

    private function parseDateTime(string $raw): DateTimeImmutable
    {
        try {
            return new DateTimeImmutable($raw);
        } catch (Throwable) {
            throw DocumentVaultProblems::fromCode(
                'invalid_subject_scope',
                422,
                detail: 'statutoryDeadlineAt must be a valid ISO-8601 date-time.',
            );
        }
    }

    /**
     * @param array<string, mixed> $job
     */
    private function outputFromJob(array $job, string $jcsDigest): RequestNodesErasureOutput
    {
        $shreddedIds = [];
        $blockedIds = [];
        $lsn = isset($job['dek_shred_lsn']) && is_string($job['dek_shred_lsn']) ? $job['dek_shred_lsn'] : null;
        foreach ($job['items'] ?? [] as $item) {
            $state = (string) ($item['state'] ?? '');
            $targetId = (string) ($item['target_id'] ?? '');
            if ($state === 'blocked_by_legal_hold') {
                $blockedIds[] = $targetId;
            } elseif (in_array($state, ['dek_shredded', 's3_purging', 's3_purged'], true)) {
                $shreddedIds[] = $targetId;
                $lsn ??= isset($item['dek_shred_lsn']) ? (string) $item['dek_shred_lsn'] : null;
            }
        }

        $pitrSafeAfter = $job['pitr_safe_after'] ?? null;
        $pitrSafeAfterIso = null;
        if (is_string($pitrSafeAfter) && $pitrSafeAfter !== '') {
            try {
                $pitrSafeAfterIso = (new DateTimeImmutable($pitrSafeAfter))->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM);
            } catch (Throwable) {
                $pitrSafeAfterIso = $pitrSafeAfter;
            }
        }

        return new RequestNodesErasureOutput(
            erasureJobId: (string) $job['id'],
            state: (string) $job['state'],
            shreddedTargetIds: $shreddedIds,
            blockedTargetIds: $blockedIds,
            dekShredLsn: $lsn,
            pitrSafeAfterIso: $pitrSafeAfterIso,
            jcsDigest: $jcsDigest,
        );
    }
}

final readonly class RequestNodesErasureInput
{
    /**
     * @param list<string> $nodeIds
     */
    public function __construct(
        public string $orchestratorRunId,
        public ?string $subjectPersonId,
        public string $legalBasis,
        public string $statutoryDeadlineAt,
        public array $nodeIds = [],
        public ?int $pitrHorizonHours = null,
    ) {}
}

final readonly class RequestNodesErasureOutput
{
    /**
     * @param list<string> $shreddedTargetIds
     * @param list<string> $blockedTargetIds
     */
    public function __construct(
        public string $erasureJobId,
        public string $state,
        public array $shreddedTargetIds,
        public array $blockedTargetIds,
        public ?string $dekShredLsn,
        public ?string $pitrSafeAfterIso,
        public string $jcsDigest,
    ) {}
}
