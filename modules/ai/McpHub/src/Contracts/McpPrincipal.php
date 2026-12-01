<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Contracts;

final readonly class McpPrincipal
{
    /**
     * @param list<string> $features
     * @param list<string> $agentCapabilities
     * @param list<string> $allowedTools
     * @param list<string> $activeRoleCapabilities
     */
    public function __construct(
        public McpIdentity $identity,
        public string $actorKind,
        public ?string $delegationRunId,
        public array $features,
        public array $agentCapabilities,
        public array $allowedTools,
        public array $activeRoleCapabilities,
        public ?McpToolConfirmation $confirmation = null,
    ) {}
}
