<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Infrastructure\Wire;

use Closure;
use FlexChassis\Kernel\Database\ExternalIoGuard;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Client\WireDeadlineClass;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexCrm\Modules\Projects\Domain\Entities\Project;
use Illuminate\Database\ConnectionInterface;
use stdClass;

/**
 * Signed Wire RPC client for `messenger.spaces.ensure_project_space`
 * (`POST /internal/v1/messenger/spaces/ensure-project-space`) (`ADR-N14`, `CF-10`, `CF-14`, `S04`).
 */
final readonly class WireMessengerProvisioningClient
{
    public const string OPERATION_ID = 'messenger.spaces.ensure_project_space';

    public const string PATH = '/internal/v1/messenger/spaces/ensure-project-space';

    private JcsCanonicalizer $jcs;

    /**
     * @param (Closure(): ?ConnectionInterface)|ConnectionInterface|null $dbGuard
     * @param (Closure(string, string, string, string): WireContext)|null $contextFactory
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
     * @param list<string> $memberUserIds
     * @param array<string, string> $principalGroupUrns
     * @return array{space_id: string, created: bool}
     */
    #[\NoDiscard]
    public function ensureProjectSpace(
        Project $project,
        string $accountId,
        string $actorUserId,
        string $operationId,
        string $idempotencyKey,
        WireDeadlineBudget $budget,
        array $memberUserIds = [],
        array $principalGroupUrns = [],
        ?string $traceparent = null,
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
            'title' => $project->title,
            'memberUserIds' => array_values(array_unique($memberUserIds)),
        ];

        $canonicalBody = $this->jcs->canonicalize(
            json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            true,
        );

        $wireContext = $this->resolveWireContext($accountId, $project->companyId, $actorUserId, 'messenger');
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
                'projects.messenger_provisioning_failed',
                sprintf('Wire %s failed with outcome %s.', self::OPERATION_ID, $receipt->result->outcome->value),
                context: [
                    'project_id' => $project->id,
                    'outcome' => $receipt->result->outcome->value,
                    'status' => $receipt->result->status,
                ],
                retryable: $receipt->result->outcome === WireOutcome::Unknown || $receipt->result->status >= 500,
                httpStatusOverride: 503,
            );
        }

        $data = $receipt->result->data instanceof stdClass ? get_object_vars($receipt->result->data) : [];
        $spaceId = isset($data['channelId']) && is_string($data['channelId']) && $data['channelId'] !== ''
            ? $data['channelId']
            : (isset($data['space_id']) && is_string($data['space_id']) && $data['space_id'] !== '' ? $data['space_id'] : $project->chatSpaceId);
        $created = (bool) ($data['created'] ?? false);

        return [
            'space_id' => $spaceId,
            'created' => $created,
        ];
    }

    private function assertOutsideTransaction(): void
    {
        $conn = $this->dbGuard instanceof Closure ? ($this->dbGuard)() : $this->dbGuard;
        if ($conn instanceof ConnectionInterface) {
            ExternalIoGuard::assertOutsideTransaction($conn, self::OPERATION_ID);
        }
    }

    private function resolveWireContext(
        string $accountId,
        string $companyId,
        string $actorUserId,
        string $audienceCell,
    ): WireContext {
        if ($this->contextFactory !== null) {
            return ($this->contextFactory)($accountId, $companyId, $actorUserId, $audienceCell);
        }

        $headerConfig = new WireHeaderConfig(
            prefix: 'FlexCrm',
            localCell: 'crm',
            cells: ['central', 'crm', 'files', 'messenger', 'feed', 'ai'],
            controlPlaneCell: 'central',
        );

        return WireContext::fromClaims([
            'account_id' => $accountId,
            'incarnation' => 'inc-1',
            'scope_id' => $companyId,
            'scope_mode' => ScopeMode::Scoped->value,
            'actor_id' => $actorUserId,
            'active_role_id' => $companyId,
            'active_role_slug' => 'project_provisioner',
            'role_revision' => 1,
            'policy_epoch' => 1,
            'access_epoch' => 1,
            'org_epoch' => 1,
            'issuer_cell' => 'crm',
            'audience_cell' => $audienceCell,
            'issued_at_unix_ms' => (int) floor(microtime(true) * 1000),
            'nonce' => bin2hex(random_bytes(12)),
            'hop_count' => 0,
        ], $headerConfig);
    }
}
