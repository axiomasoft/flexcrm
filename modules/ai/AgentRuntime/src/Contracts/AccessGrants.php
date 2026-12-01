<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Contracts;

final readonly class AccessGrants
{
    /** @param list<string> $tariffFeatures
     *  @param list<string> $agentCapabilities
     *  @param list<string> $allowedTools
     *  @param list<string> $initiatorCapabilities
     *  @param list<string> $approverCapabilities
     */
    public function __construct(
        public int $policyEpoch,
        public int $tariffEpoch,
        public array $tariffFeatures = [],
        public array $agentCapabilities = [],
        public array $allowedTools = [],
        public array $initiatorCapabilities = [],
        public bool $resourceAllowed = false,
        public array $approverCapabilities = [],
        public bool $approverResourceAllowed = false,
        public bool $trustedRecipient = false,
    ) {}
}
