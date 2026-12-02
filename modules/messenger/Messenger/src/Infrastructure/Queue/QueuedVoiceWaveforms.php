<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Queue;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\QueueRegistry;
use FlexCrm\Modules\Messenger\Application\Ports\VoiceWaveforms;

final readonly class QueuedVoiceWaveforms implements VoiceWaveforms
{
    public function __construct(private QueueRegistry $queue) {}

    public function enqueue(ScopeContext $scope, string $attachmentId): void
    {
        $binding = $scope->binding;
        if (config('queue.default') === 'sync' || $binding === null || $binding->recoveryGeneration === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.voice_worker_unavailable', 'Voice waveform worker is unavailable.', legacyCode: 'voice_worker_unavailable');
        }

        $result = $this->queue->dispatch(VoiceWaveformJob::TYPE, [
            'attachment_id' => $attachmentId,
            'account_id' => $scope->accountId,
            'incarnation' => $binding->incarnation,
            'resource_ref' => $binding->resourceRef,
            'recovery_generation' => $binding->recoveryGeneration,
        ], 'comms:comms-messages');
        if ($result === null || $result === false) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.voice_worker_unavailable', 'Voice waveform worker is unavailable.', legacyCode: 'voice_worker_unavailable');
        }
    }
}
