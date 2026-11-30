<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Application\Services;

use Closure;
use FlexCrm\Modules\AccessControl\Application\AccessExplainService;
use FlexCrm\Modules\AccessControl\Application\ActiveRoleSwitchService;
use FlexCrm\Modules\AccessControl\Application\Data\RoleMutationCommand;
use FlexCrm\Modules\AccessControl\Application\Data\RoleMutationOutcome;
use FlexCrm\Modules\AccessControl\Application\Ports\AccessCommandStorePort;
use FlexCrm\Modules\AccessControl\Application\Ports\AccessOutboxPort;
use FlexCrm\Modules\AccessControl\Application\Ports\EpochFenceRevalidatorPort;
use FlexCrm\Modules\AccessControl\Application\SixStageAccessPipeline;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;
use FlexCrm\Modules\OrgStructure\Contracts\HttpProblemException;
use RuntimeException;

final readonly class RoleMutationCoordinator
{
    public function __construct(
        private AccessPipelinePort $pipeline,
        private EpochFenceRevalidatorPort $fence,
        private AccessCommandStorePort $commands,
        private AccessOutboxPort $outbox,
    ) {}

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
            $previous = $this->commands->observeReplay($db, $command);
            if ($previous !== null) {
                return $previous;
            }
            $current = $loadState($db, true);
            if ($current != $initial) {
                throw new HttpProblemException('authorization_changed', 409, true);
            }
            RoleAntiEscalationGuard::guard($auth, $operation, $current, $licensed);
            [$outcome, $payload, $eventType] = $persist($db, $current);
            if ($payload !== null && $eventType !== null) {
                $this->commands->touchPanel($auth);
                $consumers = isset($payload['user_id']) ? ActiveRoleSwitchService::CONSUMERS : [];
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
                $status = $error instanceof HttpProblemException
                    ? $error->status
                    : (property_exists($error, 'status') && is_int($error->status) ? $error->status : null);
                if ($status !== 403) {
                    throw $error;
                }
            }
        }

        return $licensed;
    }
}
