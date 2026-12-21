<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\Wire;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\{WireOperation, WireOutcome};
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use Ramsey\Uuid\Uuid;

final readonly class ReadProjectWriteScopeClient
{
    public const string PATH = '/internal/v1/projects/read-write-scope';
    public const string OPERATION = 'projects.workspace.read_write_scope';

    public function __construct(private FeedWireClient $wire) {}

    /** One authenticated response per write. The caller retains the original monotonic deadline. */
    public function authorize(
        FeedAccess $access, string $project, string $group, int $epoch, string $action, WireDeadlineBudget $deadline,
    ): int {
        if (($access->wireClaims['issuer_cell'] ?? null) !== 'feed' || $epoch < 1
            || array_any(['role_revision', 'policy_epoch', 'access_epoch', 'org_epoch'],
                static fn (string $name): bool => !is_int($access->wireClaims[$name] ?? null) || $access->wireClaims[$name] < 1)
            || !in_array($action, ['project.feed.publish', 'project.feed.vote', 'project.feed.ack'], true)) {
            throw new DomainProblem(ProblemCategory::Authorization, 'feed.project_action_denied', 'Invalid project authority.');
        }
        $result = $this->wire->call($access, 'crm', new WireOperation(self::OPERATION, 'POST', self::PATH, mutation: false),
            Uuid::uuid7()->toString(), null, [
                'projectId' => $project, 'resourceId' => $group, 'action' => $action, 'expectedEpoch' => $epoch,
            ], $deadline);
        $data = $result->data;
        if ($result->outcome !== WireOutcome::Applied || $result->status !== 200 || $result->replayed
            || count((array) $data) !== 3 || ($data->writable ?? null) !== true || ($data->aclEpoch ?? null) !== $epoch
            || !is_int($data->projectVersion ?? null) || $data->projectVersion < 1 || $deadline->remainingMs() < 1) {
            throw new DomainProblem(ProblemCategory::Authorization, 'feed.project_write_denied', 'Fresh project permission required.');
        }

        return $data->projectVersion;
    }

    public function authorizePollVote(
        FeedAccess $access, string $project, string $group, int $epoch, WireDeadlineBudget $deadline,
    ): int {
        return $this->authorize($access, $project, $group, $epoch, 'project.feed.vote', $deadline);
    }

    public function authorizeAnnouncementAck(
        FeedAccess $access, string $project, string $group, int $epoch, WireDeadlineBudget $deadline,
    ): int {
        return $this->authorize($access, $project, $group, $epoch, 'project.feed.ack', $deadline);
    }
}
