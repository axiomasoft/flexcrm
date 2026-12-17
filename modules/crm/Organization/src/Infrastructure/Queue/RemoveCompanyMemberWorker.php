<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Infrastructure\Queue;

use App\Operations\CrmOperationIntentHandler;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Json\JcsDigest;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Organization\Application\Actions\RemoveCompanyMemberAction;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransaction;
use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgConnectionResolver;

final readonly class RemoveCompanyMemberWorker implements CrmOperationIntentHandler
{
    public function __construct(
        private RemoveCompanyMemberAction $remove,
        private OrgTransaction $transactions,
        private PgConnectionResolver $connections,
        private JcsCanonicalizer $canonical,
    ) {}

    public function kind(): string
    {
        return 'org.member.remove';
    }

    public function maxReconciliationAttempts(): int
    {
        return 6;
    }

    public function authorize(ScopeContext $scope, string $actorId, string $subjectId, string $action): void
    {
        if ($actorId === $subjectId || ($action !== 'submit' && $scope->actorId !== $actorId)) {
            throw OrganizationProblems::fromCode('tenant_scope_mismatch', 403);
        }
        // The worker verifies the pinned human session separately before the CAS and again in project().
        if ($action !== 'submit' && !$this->connections->connection()->table('org.company_members')
            ->where('user_id', $actorId)->where('company_id', $scope->scopeId)->whereNull('deleted_at')->exists()) {
            throw OrganizationProblems::fromCode('membership_revoked', 403);
        }
    }

    public function reconcile(array $command, int $deadlineNs): ?array
    {
        // This is a purely local operation. A claimed uncertain row cannot have a
        // committed projection because projection and the succeeded CAS are atomic.
        return null;
    }

    public function submit(array $command, int $deadlineNs): array
    {
        $result = ['state' => 'succeeded', 'result_ref' => $command['subject_id']];
        try {
            $this->transactions->run(fn () => $this->remove->validate($command));
        } catch (DomainProblem $error) {
            if ($error->isRetryable() || $error->httpStatus() >= 500) {
                throw $error;
            }
            $result = ['state' => 'failed', 'error_code' => 'org.membership_changed'];
        }
        if (hrtime(true) >= $deadlineNs) {
            return ['state' => 'uncertain', 'error_code' => 'operation.unconfirmed'];
        }
        $digest = $this->canonical->canonicalizeValue([$command['operation_id'], $command['input_digest'], $result], zeroFloat: true);

        return $result + ['receipt_digest' => JcsDigest::ofCanonical($digest)->value];
    }

    public function project(array $command, array $outcome): void
    {
        if ($outcome['state'] === 'succeeded') {
            $this->remove->execute($command);
        }
    }
}
