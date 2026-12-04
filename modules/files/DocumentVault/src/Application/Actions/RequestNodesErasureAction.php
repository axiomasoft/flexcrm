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

        $jcsDigest = JcsDigest::ofCanonical($this->jcs->canonicalizeValue([
            'account_id' => strtolower($accountId),
            'orchestrator_run_id' => strtolower($input->orchestratorRunId),
            'subject_person_id' => $input->subjectPersonId !== null ? strtolower($input->subjectPersonId) : null,
        ]))->value;

        // 30d JCS idempotency replay check by orchestrator_run_id
        $existing = $this->erasureJobs->findByOrchestratorRunId($accountId, strtolower($input->orchestratorRunId));
        if ($existing !== null) {
            return $this->outputFromExisting($existing, $jcsDigest);
        }

        if ($input->subjectPersonId !== null
            && $this->erasureJobs->hasActiveJobForSubject($accountId, strtolower($input->subjectPersonId))) {
            throw DocumentVaultProblems::fromCode(
                'erasure_already_in_progress',
                409,
                detail: 'An active erasure job is already in progress for this data subject.',
            );
        }

        $targets = [];
        $seenKeys = [];
        if ($input->subjectPersonId !== null) {
            foreach ($this->subjectEnumerator->enumerateDataSubjectTargets($accountId, strtolower($input->subjectPersonId)) as $target) {
                $key = $target['target_type'].':'.strtolower($target['target_id']);
                if (! isset($seenKeys[$key])) {
                    $seenKeys[$key] = true;
                    $targets[] = [
                        'target_type' => $target['target_type'],
                        'target_id' => strtolower($target['target_id']),
                        'node_id' => isset($target['node_id']) ? strtolower((string) $target['node_id']) : null,
                    ];
                }
            }
        }
        foreach ($input->nodeIds as $nodeId) {
            $normalizedNodeId = strtolower($nodeId);
            $key = 'node:'.$normalizedNodeId;
            if (! isset($seenKeys[$key])) {
                $seenKeys[$key] = true;
                $targets[] = ['target_type' => 'node', 'target_id' => $normalizedNodeId, 'node_id' => $normalizedNodeId];
            }
        }

        $referenceNow = $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $jobItems = array_map(
            static fn (array $t): array => ['target_type' => $t['target_type'], 'target_id' => $t['target_id']],
            $targets,
        );

        $job = $this->erasureJobs->createJobWithItems([
            'account_id' => $accountId,
            'orchestrator_run_id' => strtolower($input->orchestratorRunId),
            'subject_person_id' => $input->subjectPersonId !== null ? strtolower($input->subjectPersonId) : null,
            'legal_basis' => trim($input->legalBasis),
            'statutory_deadline_at' => $deadlineAt->format('Y-m-d H:i:s.uP'),
            'state' => $targets === [] ? 'nothing_matched' : 'awaiting_pitr_horizon',
        ], $jobItems);

        if ($targets === []) {
            return new RequestNodesErasureOutput(
                erasureJobId: (string) $job['id'],
                state: 'nothing_matched',
                shreddedTargetIds: [],
                blockedTargetIds: [],
                dekShredLsn: null,
                pitrSafeAfterIso: null,
                jcsDigest: $jcsDigest,
            );
        }

        // Evaluate LegalHolds in 1 Read CTE (`<= 8 ms`) including any linked node_id for blob_pointers
        $evalTargets = [];
        foreach ($targets as $target) {
            $evalTargets[] = ['target_type' => $target['target_type'], 'target_id' => $target['target_id']];
            if ($target['node_id'] !== null && $target['node_id'] !== $target['target_id']) {
                $evalTargets[] = ['target_type' => 'node', 'target_id' => $target['node_id']];
            }
        }
        $holdResults = $this->holds->evaluateBatch($accountId, $companyId, $evalTargets);

        $shredTargets = [];
        $blockedItems = [];
        $shreddedIds = [];
        $blockedIds = [];

        foreach ($targets as $target) {
            $primaryKey = $target['target_type'].':'.$target['target_id'];
            $primaryEval = $holdResults[$primaryKey] ?? ['held' => false, 'hold_ids' => []];
            $nodeEval = ($target['node_id'] !== null && $target['node_id'] !== $target['target_id'])
                ? ($holdResults['node:'.$target['node_id']] ?? ['held' => false, 'hold_ids' => []])
                : ['held' => false, 'hold_ids' => []];

            $blockingHoldIds = array_values(array_unique([
                ...$primaryEval['hold_ids'],
                ...$nodeEval['hold_ids'],
            ]));

            if ($primaryEval['held'] || $nodeEval['held'] || $blockingHoldIds !== []) {
                $blockedItems[] = [
                    'target_type' => $target['target_type'],
                    'target_id' => $target['target_id'],
                    'blocking_hold_ids' => $blockingHoldIds,
                ];
                $blockedIds[] = $target['target_id'];
            } else {
                $shredTargets[] = [
                    'target_type' => $target['target_type'],
                    'target_id' => $target['target_id'],
                ];
                $shreddedIds[] = $target['target_id'];
            }
        }

        $pitrHorizonHours = max(1, $input->pitrHorizonHours ?? self::DEFAULT_PITR_HORIZON_HOURS);
        $pitrSafeAfter = $shredTargets !== []
            ? $referenceNow->modify(sprintf('+%d hours', $pitrHorizonHours))
            : null;

        $updatedJob = $this->erasureJobs->shredPhase1InTransaction(
            accountId: $accountId,
            erasureJobId: (string) $job['id'],
            shredTargets: $shredTargets,
            blockedItems: $blockedItems,
            pitrSafeAfter: $pitrSafeAfter,
        );

        return new RequestNodesErasureOutput(
            erasureJobId: (string) $updatedJob['id'],
            state: (string) $updatedJob['state'],
            shreddedTargetIds: $shreddedIds,
            blockedTargetIds: $blockedIds,
            dekShredLsn: isset($updatedJob['dek_shred_lsn']) ? (string) $updatedJob['dek_shred_lsn'] : null,
            pitrSafeAfterIso: $pitrSafeAfter?->format(DATE_ATOM),
            jcsDigest: $jcsDigest,
        );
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
     * @param array<string, mixed> $existing
     */
    private function outputFromExisting(array $existing, string $jcsDigest): RequestNodesErasureOutput
    {
        $shreddedIds = [];
        $blockedIds = [];
        $lsn = null;
        foreach ($existing['items'] ?? [] as $item) {
            $state = (string) ($item['state'] ?? '');
            $targetId = (string) ($item['target_id'] ?? '');
            if ($state === 'blocked_by_legal_hold') {
                $blockedIds[] = $targetId;
            } elseif (in_array($state, ['dek_shredded', 's3_purged'], true)) {
                $shreddedIds[] = $targetId;
                $lsn ??= isset($item['dek_shred_lsn']) ? (string) $item['dek_shred_lsn'] : null;
            }
        }

        return new RequestNodesErasureOutput(
            erasureJobId: (string) $existing['id'],
            state: (string) $existing['state'],
            shreddedTargetIds: $shreddedIds,
            blockedTargetIds: $blockedIds,
            dekShredLsn: $lsn,
            pitrSafeAfterIso: isset($existing['pitr_safe_after']) ? (string) $existing['pitr_safe_after'] : null,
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
