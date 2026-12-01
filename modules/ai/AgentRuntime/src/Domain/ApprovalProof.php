<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Domain;

use FlexCrm\Modules\AgentRuntime\Contracts\RuntimePrincipal;

final readonly class ApprovalProof
{
    public function __construct(
        public RuntimePrincipal $approver,
        public ConfirmationChannel $channel,
        public string $digest,
        public string $key,
        public string $fingerprint,
    ) {}
}
