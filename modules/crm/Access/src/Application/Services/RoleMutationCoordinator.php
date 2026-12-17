<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Services;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Access\Domain\Problems\AccessControlProblems;
use Closure;
use FlexCrm\Modules\Access\Application\AccessExplainService;
use FlexCrm\Modules\Access\Application\ActiveRoleSwitchService;
use FlexCrm\Modules\Access\Application\Data\RoleMutationCommand;
use FlexCrm\Modules\Access\Application\Data\RoleMutationOutcome;
use FlexCrm\Modules\Access\Application\Ports\AccessCommandStore;
use FlexCrm\Modules\Access\Application\Ports\AccessOutbox;
use FlexCrm\Modules\Access\Application\Ports\EpochFenceRevalidator;
use FlexCrm\Modules\Access\Application\SixStageAccessPipeline;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Access\Infrastructure\Repositories\ExplainObjectAccessRepository;
use RuntimeException;

final readonly class RoleMutationCoordinator
{
    public function __construct(
        private AccessPipeline $pipeline,
        private EpochFenceRevalidator $fence,
        private AccessCommandStore $commands,
        private AccessOutbox $outbox,
        private ExplainObjectAccessRepository $repository,
    ) {}

    public function assertPreviewAllowed(PreparedAuthorization $auth, string $change, array $state): void
    {
        $licensed = $change === 'grant' ? $this->resolveLicensedGrants($auth, $state['matrix']) : [];
        RoleAntiEscalationGuard::guard($auth, $change, $state, $licensed);
    }

    /**
     * @param Closure(object, bool): array<string, mixed> $loadState
     * @param Closure(object, array<string, mixed>): array{RoleMutationOutcome, ?array<string, mixed>, ?string} $persist
     */
    public function run(
        PreparedAuthorization $auth,
        RoleMutationCommand $command,
        string $operation,
        bool $checkDelegatedGrants,
        Closure $loadState,
        Closure $persist,
    ): RoleMutationOutcome {
        $db = $auth->connection;
        SixStageAccessPipeline::assertOutsideTransaction($db);
        $initial = $this->pipeline->execute($auth, static fn (object $conn): array => $loadState($conn, false));
        $licensed = $checkDelegatedGrants ? $this->resolveLicensedGrants($auth, $initial['matrix']) : [];
        RoleAntiEscalationGuard::guard($auth, $operation, $initial, $licensed);

        return $this->commands->withinAuthorityTransaction($auth, function () use (
            $auth, $command, $operation, $initial, $licensed, $db, $loadState, $persist,
        ): RoleMutationOutcome {
            $this->commands->tryLockCommand($db, $command);
            $this->fence->revalidate($auth, $db);
            $assignmentChange = in_array($operation, ['grant', 'revoke'], true);
            $user = $initial['assignment']->principal_id ?? $command->userId;
            $department = $initial['assignment']->department_id ?? $command->departmentId;
            if ($assignmentChange) {
                if ($user === null || ($initial['assignment']->principal_type ?? 'user') !== 'user') {
                    throw AccessControlProblems::fromCode('resource_not_found', 404);
                }
                $this->repository->lockChange($db, $auth, $user);
            }
            $previous = $this->commands->observeReplay($db, $command);
            if ($previous !== null && !$assignmentChange) {
                return $previous;
            }
            $current = $loadState($db, true);
            if ($current != $initial) {
                throw AccessControlProblems::fromCode('authorization_changed', 409, retryable: true);
            }
            RoleAntiEscalationGuard::guard($auth, $operation, $current, $licensed);
            if ($assignmentChange) {
                $visibility = $this->repository->admit($db, $auth, $user, $department, $command->permissions);
            }
            if ($previous !== null) {
                return $previous;
            }
            if ($operation === 'revoke' && $command->ifMatch === null) {
                $this->repository->protectAdministrator($db, $auth, $current['target'], $current['assignment']);
            }
            if ($assignmentChange && $command->ifMatch !== null) {
                $forecast = $this->repository->forecast(
                    $db, $auth, $visibility, $operation, $user, $current['target'], $department,
                    $command->isDefault, $current['assignment']->id ?? null,
                );
                if (!hash_equals($forecast['ifMatch'], $command->ifMatch)) {
                    throw AccessControlProblems::fromCode('assignment_changed', 412);
                }
            }
            if ($assignmentChange) {
                $this->fence->revalidate($auth, $db, wire: true);
            }
            [$outcome, $payload, $eventType] = $persist($db, $current);
            if ($payload !== null && $eventType !== null) {
                if ($assignmentChange && ($current['assignment']->principal_type ?? 'user') === 'user') {
                    $this->repository->invalidate($db, $auth, $payload['user_id']);
                }
                $this->commands->touchPanel($auth);
                $consumers = $assignmentChange ? [...ActiveRoleSwitchService::CONSUMERS, 'events_audit'] : [];
                $traceparent = $command->traceparent !== '' ? $command->traceparent : ActiveRoleSelectionPolicy::newTraceparent();
                $this->outbox->publishRoleChange($db, $auth, $command->operationId, $traceparent, $payload, $eventType, $consumers);
            }
            $this->commands->rememberOutcome($db, $command, $outcome);

            return $outcome;
        });
    }

    /**
     * Evaluating delegated grants may use entitlement or authorization caches. Do this at Tx0.
     *
     * @param array<string, array<string, mixed>> $matrix
     * @return array<string, true>
     */
    private function resolveLicensedGrants(PreparedAuthorization $auth, array $matrix): array
    {
        $licensed = [];
        foreach ($matrix as $permission => $grant) {
            if ($grant['effect'] !== 'allow') {
                continue;
            }
            try {
                $grantAuth = $this->pipeline->prepare($permission, [], AccessExplainService::featureFor($permission), collection: true);
                if ($grantAuth->policyEpoch === $auth->policyEpoch && !$grantAuth->staleEntitlements
                    && $grantAuth->roleRevision === $auth->roleRevision && $grantAuth->accessEpoch === $auth->accessEpoch
                    && $grantAuth->orgScopeEpoch === $auth->orgScopeEpoch && $grantAuth->sessionEpoch === $auth->sessionEpoch) {
                    $licensed[$permission] = true;
                }
            } catch (RuntimeException $error) {
                $status = $error instanceof DomainProblem
                    ? $error->httpStatus()
                    : (property_exists($error, 'status') && is_int($error->status) ? $error->status : null);
                if ($status !== 403) {
                    throw $error;
                }
            }
        }

        return $licensed;
    }
}
