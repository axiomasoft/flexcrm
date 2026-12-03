<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Services;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use Closure;
use FlexCrm\Modules\Organization\Application\Ports\CustodyEffectStore;
use FlexCrm\Modules\Organization\Application\Ports\CustodyIntentStore;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransaction;
use LogicException;
use Throwable;

final readonly class QuotaCustodyFence
{
    public function __construct(
        private OrgTransaction $transactions,
        private CustodyEffectStore $effects,
        private CustodyIntentStore $intents,
    ) {}

    /**
     * @param  array<string, mixed>  $ctx
     * @param  array<string, mixed>  $input
     * @return array{id: string, scope_id: string, operation_id: string, status: string, remote_status: ?int}
     */
    public function lockEffect(array $ctx, string $kind, string $key, array $input): array
    {
        $scope = $this->transactions->scope();
        if ($scope->accountId !== $ctx['account_id'] || $scope->incarnation !== $ctx['incarnation']
            || $scope->scopeId !== $ctx['company_id'] || $scope->actorId !== $ctx['actor_id']
            || $scope->scopeMode->value !== $ctx['company_mode'] || $scope->activeRoleId !== $ctx['active_role_id']
            || $scope->activeRoleSlug !== $ctx['active_role_slug']
            || $ctx['issuer_cell'] !== 'crm' || $ctx['audience_cell'] !== 'central') {
            throw OrganizationProblems::fromCode('tenant_scope_mismatch', 403);
        }
        if (!$this->transactions->acquireAdvisoryXactLock('org:occupancy:'.$ctx['account_id'].':'.$kind.':'.$key)) {
            throw OrganizationProblems::fromCode('command_in_progress', 409, true);
        }

        return $this->effects->prepareOperation($ctx['account_id'], (string) $ctx['company_id'], $kind, $key, $input);
    }

    /**
     * @param  array{id: string, scope_id: string, operation_id: string, status: string, remote_status: ?int}  $effect
     * @param  array<string, mixed>|null  $reply
     * @param  array<string, mixed>|null  $data
     */
    public function transition(array $effect, string $target, ?array $reply = null, ?array $data = null, ?string $error = null): void
    {
        $ok = $this->effects->finalizeCas(
            $effect['id'], $effect['scope_id'], $effect['status'], $effect['operation_id'],
            $target, (bool) ($reply['replayed'] ?? false), $reply['status'] ?? null, $data, $error,
        );
        if (!$ok) {
            throw new LogicException('An occupancy transition lost its transaction fence.');
        }
    }

    /** @param array{status: string} $effect */
    public function requireSubmitting(array $effect): void
    {
        if ($effect['status'] !== 'submitting') {
            throw OrganizationProblems::fromCode('custody_failed', 409);
        }
    }

    public static function isAllocation(string $ref): bool
    {
        return preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $ref) === 1
            && $ref !== '00000000-0000-0000-0000-000000000000';
    }

    /**
     * @param  array<string, mixed>  $ctx
     * @param  array<string, mixed>  $durable
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $reply
     * @param  Closure(string, string): void  $finalizeLocal
     */
    public function finalizeOrCompensate(
        array $ctx, string $acquire, string $release, string $key, array $durable,
        array $input, string $allocation, array $reply, Closure $finalizeLocal,
    ): bool {
        try {
            return $this->transactions->run(function () use ($ctx, $acquire, $key, $durable, $allocation, $finalizeLocal, $reply): bool {
                $effect = $this->lockEffect($ctx, $acquire, $key, $durable);
                if ($effect['status'] === 'completed') {
                    return false;
                }
                $this->requireSubmitting($effect);
                $finalizeLocal($effect['operation_id'], $allocation);
                $this->transition($effect, 'completed', $reply, ['allocation_ref' => $allocation]);

                return true;
            });
        } catch (Throwable $error) {
            $failure = $this->effects->classifyPermanentFailure($error);
            if ($failure === null) {
                throw $error;
            }
            $compensated = $this->transactions->run(function () use ($ctx, $acquire, $key, $durable, $input, $allocation, $release, $reply, $failure): bool {
                $effect = $this->lockEffect($ctx, $acquire, $key, $durable);
                if ($effect['status'] === 'completed') {
                    return false;
                }
                if ($effect['status'] === 'failed') {
                    return true;
                }
                $this->requireSubmitting($effect);
                $intent = $this->intents->enqueue(
                    $ctx['account_id'], (string) $ctx['company_id'], $release, $effect['operation_id'].':rollback',
                    ['context' => $ctx['claims'], 'input' => $input + ['allocation_ref' => $allocation]],
                );
                $this->transition($effect, 'failed', $reply, [
                    'release_operation_id' => $intent['operation_id'], 'allocation_ref' => $allocation,
                ], $failure);

                return true;
            });
            if ($compensated) {
                throw $error;
            }

            return false;
        }
    }
}
