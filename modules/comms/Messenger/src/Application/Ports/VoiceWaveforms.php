<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Ports;

use FlexChassis\Kernel\Scope\ScopeContext;

interface VoiceWaveforms
{
    public function enqueue(ScopeContext $scope, string $attachmentId): void;
}
