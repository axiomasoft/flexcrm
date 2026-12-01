<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Erasure\Services;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Messenger\Application\Erasure\ErasureCellReceipt;
use FlexCrm\Modules\Messenger\Application\Erasure\Ports\{ErasureJobs, ErasureParticipants, FinalizeErasure};
use FlexCrm\Modules\Messenger\Domain\MessengerProblem;
use Ramsey\Uuid\Uuid;
use Throwable;

final readonly class SubjectErasureOrchestrator
{
    public const array REQUIRED_SPACES = ['chatom_ent_space_state', 'chatom_msg_space_state', 'chatom_omni_space_state'];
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

            throw new MessengerProblem(503, $failed ? 'preflight_failed' : 'erasure_dependency_unavailable');
        }

        return $this->jobs->checkpoint($scope, $id, $lease, $changes);
    }

    private function changes(ScopeContext $scope, array $job): array
    {
        return match ($job['phase']) {
            1 => $this->preflight($scope),
            2 => $this->sessions($scope, $job),
            3 => $this->files($scope, $job),
            4 => $this->chunk($this->participants->content($scope, $job, self::BATCH_SIZE), 5),
            5 => $this->derived($scope, $job),
            6 => $this->reconcile($scope, $job),
        };
    }

    private function preflight(ScopeContext $scope): array
    {
        $spaces = $this->participants->preflight($scope);
        sort($spaces, SORT_STRING);
        if ($spaces !== self::REQUIRED_SPACES) {
            throw new \RuntimeException('Erasure preflight did not verify every required Chatom space.');
        }

        return ['phase' => 2, 'status' => 'running', 'spaces_checked' => $spaces];
    }

    private function sessions(ScopeContext $scope, array $job): array
    {
        $this->participants->terminateSessions($scope, $job);

        return ['phase' => 3];
    }

    private function files(ScopeContext $scope, array $job): array
    {
        $receipt = $this->participants->files($scope, $job);

        return $this->record($job, 'files', $receipt) + ($receipt->terminal() ? ['phase' => 4] : ['retry_seconds' => 15]);
    }

    private function derived(ScopeContext $scope, array $job): array
    {
        if (($job['checkpoint']['derived_completed'] ?? false) !== true) {
            $next = $this->participants->derived($scope, $job, self::BATCH_SIZE);

            return ['checkpoint' => $next ?? ['derived_completed' => true]];
        }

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
        if (($job['cell_receipts_json']['files']['status'] ?? null) === 'accepted') {
            return $this->record($job, 'files', $this->participants->files($scope, $job));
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
        foreach (['files', 'ai'] as $cell) {
            if (!in_array($receipts[$cell]['status'] ?? null, ['completed', 'legally_held'], true)) {
                return false;
            }
        }

        return true;
    }
}
