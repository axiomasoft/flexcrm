<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Queue;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\QueueRegistry;
use FlexCrm\Modules\Messenger\Application\Ports\VoiceWaveforms;
use FlexCrm\Modules\Messenger\Domain\MessengerProblem;

final readonly class QueuedVoiceWaveforms implements VoiceWaveforms
{
    public function __construct(private QueueRegistry $queue) {}

    public function enqueue(ScopeContext $scope, string $attachmentId): void
    {
        $binding = $scope->binding;
        if (config('queue.default') === 'sync' || $binding === null || $binding->recoveryGeneration === null) {
            throw new MessengerProblem(503, 'voice_worker_unavailable');
        }

        $result = $this->queue->dispatch(VoiceWaveformJob::TYPE, [
            'attachment_id' => $attachmentId,
            'account_id' => $scope->accountId,
            'incarnation' => $binding->incarnation,
            'resource_ref' => $binding->resourceRef,
            'recovery_generation' => $binding->recoveryGeneration,
        ], 'comms:comms-messages');
        if ($result === null || $result === false) {
            throw new MessengerProblem(503, 'voice_worker_unavailable');
        }
    }
}
