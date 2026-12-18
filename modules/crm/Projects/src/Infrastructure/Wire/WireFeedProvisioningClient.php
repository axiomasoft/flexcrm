<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Infrastructure\Wire;

use Closure;
use FlexChassis\Kernel\Database\ExternalIoGuard;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Projects\Application\Services\ProjectProvisioningOrchestrator;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Client\WireDeadlineClass;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexCrm\Modules\Projects\Domain\Entities\Project;
use Illuminate\Database\ConnectionInterface;

/**
 * Signed Wire RPC client for `feed.groups.ensure_project_group`
 * (`POST /internal/v1/feed/groups/ensure-project-group`) (`ADR-N14`, `CF-10`, `CF-14`, `S04`).
 */
final readonly class WireFeedProvisioningClient
{
    public const string OPERATION_ID = 'feed.groups.ensure_project_group';

    public const string PATH = '/internal/v1/feed/groups/ensure-project-group';

    private JcsCanonicalizer $jcs;

    /**
     * @param (Closure(): ?ConnectionInterface)|ConnectionInterface|null $dbGuard
     * @param (Closure(string, string, string, string, string, string, ?object): WireContext)|null $contextFactory
     */
    public function __construct(
        private WireClient $wire,
        private mixed $dbGuard = null,
        private ?Closure $contextFactory = null,
        ?JcsCanonicalizer $jcs = null,
    ) {
        $this->jcs = $jcs ?? new JcsCanonicalizer();
    }

    /**
     * @param list<string> $initialMemberIds
     * @param array<string, string> $principalGroupUrns
     * @return array{group_id: string, created: bool}
     */
    #[\NoDiscard]
    public function ensureProjectFeedGroup(
        Project $project,
        string $accountId,
        string $actorUserId,
        string $operationId,
        string $idempotencyKey,
        WireDeadlineBudget $budget,
        array $initialMemberIds = [],
        array $principalGroupUrns = [],
        ?string $traceparent = null,
        ?object $lease = null,
    ): array {
        $this->assertOutsideTransaction();

        $remainingMs = $budget->remainingMs();
        if ($remainingMs < WireDeadlineBudget::CALLER_MIN_MS) {
            throw new DomainProblem(
                ProblemCategory::Timeout,
                'projects.wire_deadline_budget_insufficient',
                sprintf(
                    'Aborting %s: caller remaining budget %dms is below %dms minimum.',
                    self::OPERATION_ID,
                    $remainingMs,
                    WireDeadlineBudget::CALLER_MIN_MS,
                ),
                context: [
                    'operation' => self::OPERATION_ID,
                    'remaining_ms' => $remainingMs,
                    'min_caller_ms' => WireDeadlineBudget::CALLER_MIN_MS,
                ],
                retryable: true,
                httpStatusOverride: 504,
            );
        }

        $payload = [
            'projectId' => $project->id,
            'name' => $project->title,
            'aclEpoch' => $project->aclEpoch,
            'initialMemberIds' => array_values(array_unique($initialMemberIds)),
        ];

        $canonicalBody = $this->jcs->canonicalize(
            json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            true,
        );

        $wireContext = ($this->contextFactory ?? throw new DomainProblem(ProblemCategory::Authorization,
            'projects.missing_authority', 'Verified project authority is required.'))(
            $accountId, $project->companyId, $actorUserId, 'feed', $project->id, $operationId, $lease,
        );
        $receipt = $this->wire->call(
            operation: new WireOperation(self::OPERATION_ID, 'POST', self::PATH),
            context: $wireContext,
            operationId: $operationId,
            idempotencyKey: $idempotencyKey,
            json: $canonicalBody,
            traceparent: $traceparent,
            class: WireDeadlineClass::Standard,
            budget: $budget,
        );

        if ($receipt->result->outcome !== WireOutcome::Applied) {
            throw new DomainProblem(
                ProblemCategory::Unavailable,
                'projects.feed_provisioning_failed',
                sprintf('Wire %s failed with outcome %s.', self::OPERATION_ID, $receipt->result->outcome->value),
                context: [
                    'project_id' => $project->id,
                    'outcome' => $receipt->result->outcome->value,
                    'status' => $receipt->result->status,
                    'owner_error' => $receipt->result->problem->error_code ?? null,
                ],
                retryable: $receipt->result->outcome === WireOutcome::Unknown
                    || ($receipt->result->problem->retryable ?? false) === true,
                httpStatusOverride: 503,
            );
        }

        $data = $receipt->result->data;
        if ($receipt->result->status !== 200 || ($data->projectId ?? null) !== $project->id
            || !is_string($data->groupId ?? null) || $data->groupId === '' || !is_bool($data->created ?? null)) {
            throw ProjectProvisioningOrchestrator::incomplete('feed');
        }

        return ['group_id' => $data->groupId, 'created' => $data->created];
    }

    private function assertOutsideTransaction(): void
    {
        $conn = $this->dbGuard instanceof Closure ? ($this->dbGuard)() : $this->dbGuard;
        if ($conn instanceof ConnectionInterface) {
            ExternalIoGuard::assertOutsideTransaction($conn, self::OPERATION_ID);
        }
    }
}
