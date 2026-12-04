<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Queries;

use FlexCrm\Modules\DocumentVault\Domain\Contracts\ErasureJobRepository;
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

/**
 * Reads erasure job progress, blocked LegalHold items, and RKN Order No. 179 artifacts
 * in 1 Read Query (`<= 3 ms`, `Wire #13`, `files.nodes.get_erasure_status`).
 */
#[Operation(
    id: 'files.nodes.get_erasure_status',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'Get 152-FZ erasure job status and Roskomnadzor Order No. 179 act artifacts.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/files/erasure-jobs/{erasureJobId}')]
#[ExposeWire(
    path: '/internal/v1/files/nodes/get-erasure-status',
    allowedCallers: ['central', 'feed', 'messenger'],
    mutation: false,
)]
#[RequiresPermission('compliance.erasure.read')]
#[RequiresEntitlement(appSlot: 'plan:base')]
final readonly class GetNodesErasureStatusQuery
{
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    public function __construct(private ErasureJobRepository $erasureJobs) {}

    #[\NoDiscard]
    public function execute(GetNodesErasureStatusInput $input, OperationContext $ctx): GetNodesErasureStatusOutput
    {
        if (preg_match(self::UUID_PATTERN, $input->erasureJobId) !== 1) {
            throw DocumentVaultProblems::fromCode('validation_failed', 422, detail: 'Valid erasureJobId UUID is required.');
        }

        $job = $this->erasureJobs->findById($ctx->accountId->value, strtolower($input->erasureJobId));
        if ($job === null) {
            throw DocumentVaultProblems::fromCode('erasure_job_not_found', 404, detail: 'Erasure job not found.');
        }

        $rawExtract = $job['rkn179_log_extract'] ?? null;
        if (is_string($rawExtract) && $rawExtract !== '') {
            $decoded = json_decode($rawExtract, true);
            $rawExtract = is_array($decoded) ? $decoded : null;
        }

        return new GetNodesErasureStatusOutput(
            erasureJobId: (string) $job['id'],
            orchestratorRunId: (string) $job['orchestrator_run_id'],
            state: (string) $job['state'],
            pitrSafeAfterIso: isset($job['pitr_safe_after']) ? (string) $job['pitr_safe_after'] : null,
            rkn179LogExtract: is_array($rawExtract) ? $rawExtract : null,
            rkn179ActNodeId: isset($job['rkn179_act_node_id']) ? (string) $job['rkn179_act_node_id'] : null,
            items: is_array($job['items'] ?? null) ? $job['items'] : [],
            completedAtIso: isset($job['completed_at']) ? (string) $job['completed_at'] : null,
        );
    }
}

final readonly class GetNodesErasureStatusInput
{
    public function __construct(public string $erasureJobId) {}
}

final readonly class GetNodesErasureStatusOutput
{
    /**
     * @param ?array<string, mixed> $rkn179LogExtract
     * @param list<array<string, mixed>> $items
     */
    public function __construct(
        public string $erasureJobId,
        public string $orchestratorRunId,
        public string $state,
        public ?string $pitrSafeAfterIso,
        public ?array $rkn179LogExtract,
        public ?string $rkn179ActNodeId,
        public array $items,
        public ?string $completedAtIso,
    ) {}
}
