<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Erasure\Services;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Audit\Application\Erasure\ErasureCellReceipt;
use FlexCrm\Modules\Audit\Application\Erasure\Ports\{ErasureJobs, ErasureParticipants, FinalizeErasure};
use Ramsey\Uuid\Uuid;
use Throwable;

final readonly class SubjectErasureOrchestrator
{
    public const array REQUIRED_SPACES = ['audit', 'feed'];
    public const string DELETED_USER = '00000000-0000-7000-8000-000000000001';
    public const int BATCH_SIZE = 500;

    public function __construct(
        private ErasureJobs $jobs,
        private ErasureParticipants $participants,
        private FinalizeErasure $finalize,
    ) {}

    /** One bounded phase or chunk per invocation. Remote work runs between short checkpoint transactions. */
    public function advance(ScopeContext $scope, string $id): array
    {
        $lease = Uuid::uuid7()->toString();
        $job = $this->jobs->claim($scope, $id, $lease);
        if ($job === null) {
            return $this->jobs->job($scope, $id);
        }

        try {
            if ($job['phase'] === 6 && $this->allTerminal($job['cell_receipts_json'])) {
                return $this->finalize->complete($scope, $job, $lease);
            }
            $changes = $this->changes($scope, $job);
        } catch (Throwable) {
            $failed = $job['phase'] === 1;
            $this->jobs->checkpoint($scope, $id, $lease, $failed ? ['status' => 'preflight_failed', 'retry_seconds' => 60] : ['retry_seconds' => 30]);

            throw new DomainProblem(
                ProblemCategory::Unavailable,
                $failed ? 'audit.preflight_failed' : 'audit.erasure_dependency_unavailable',
                $failed ? 'Erasure preflight failed.' : 'Erasure dependency unavailable.',
                legacyCode: $failed ? 'preflight_failed' : 'erasure_dependency_unavailable',
            );
        }

        return $this->jobs->checkpoint($scope, $id, $lease, $changes);
    }

    private function changes(ScopeContext $scope, array $job): array
    {
        return match ($job['phase']) {
            1 => $this->preflight($scope),
            2 => $this->messenger($scope, $job),
            3 => $this->files($scope, $job),
            4 => $this->chunk($this->participants->feed($scope, $job, self::BATCH_SIZE), 5),
            5 => $this->knowKit($scope, $job),
            6 => $this->reconcile($scope, $job),
        };
    }

    private function preflight(ScopeContext $scope): array
    {
        $spaces = $this->participants->preflight($scope);
        sort($spaces, SORT_STRING);
        if ($spaces !== self::REQUIRED_SPACES) {
            throw new \RuntimeException('Erasure preflight did not verify every required local domain.');
        }

        return ['phase' => 2, 'status' => 'running', 'spaces_checked' => $spaces];
    }

    private function messenger(ScopeContext $scope, array $job): array
    {
        $receipt = $this->participants->messenger($scope, $job);

        return $this->record($job, 'messenger', $receipt)
            + ($receipt->terminal() || $receipt->status === 'accepted' ? ['phase' => 3] : ['retry_seconds' => 15]);
    }

    private function files(ScopeContext $scope, array $job): array
    {
        $receipt = $this->participants->files($scope, $job);

        return $this->record($job, 'files', $receipt) + ($receipt->terminal() ? ['phase' => 4] : ['retry_seconds' => 15]);
    }

    private function knowKit(ScopeContext $scope, array $job): array
    {
        return $this->record($job, 'ai', $this->participants->knowKit($scope, $job)) + [
            'phase' => 6, 'checkpoint' => [], 'status' => 'awaiting_cell_completion',
        ];
    }

    private function chunk(?array $next, int $nextPhase): array
    {
        return $next === null ? ['checkpoint' => [], 'phase' => $nextPhase] : ['checkpoint' => $next];
    }

    private function reconcile(ScopeContext $scope, array $job): array
    {
        if (in_array($job['cell_receipts_json']['files']['status'] ?? null, [null, 'accepted'], true)) {
            return $this->record($job, 'files', $this->participants->files($scope, $job));
        }
        $messengerStatus = $job['cell_receipts_json']['messenger']['status'] ?? null;
        if ($messengerStatus === null || $messengerStatus === 'accepted') {
            $receipt = $this->participants->messenger($scope, $job);

            return $this->record($job, 'messenger', $receipt) + ($receipt->terminal() ? [] : ['retry_seconds' => 15]);
        }
        if (($job['cell_receipts_json']['ai']['status'] ?? null) === 'accepted') {
            return $this->record($job, 'ai', $this->participants->knowKit($scope, $job)) + ['retry_seconds' => 15];
        }

        throw new \RuntimeException('A required cell receipt is missing.');
    }

    private function record(array $job, string $cell, ErasureCellReceipt $receipt): array
    {
        $receipts = $job['cell_receipts_json'];
        if (isset($receipts[$cell]) && $receipts[$cell]['operation_id'] !== $receipt->operationId) {
            throw new \UnexpectedValueException('Erasure reconciliation returned the wrong operation.');
        }
        $receipts[$cell] = $receipt->toArray();

        return ['cell_receipts_json' => $receipts, 'held_artifacts' => $receipts['files']['holds'] ?? []];
    }

    private function allTerminal(array $receipts): bool
    {
        foreach (['messenger', 'files', 'ai'] as $cell) {
            if (!in_array($receipts[$cell]['status'] ?? null, ['completed', 'legally_held'], true)) {
                return false;
            }
        }

        return true;
    }
}
