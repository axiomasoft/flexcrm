<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Application\Actions;

use FlexCrm\Modules\AgentRuntime\Application\Ports\{RunStateStore, ToolExecutor};
use FlexCrm\Modules\AgentRuntime\Application\Services\{ArgumentsFingerprint, BoundaryGuard, CanonicalToolRegistry, ConfirmationGate, DualNarrowingAuthorizer, PiiMaskingGateway, PiiToolArgumentDemasker};
use FlexCrm\Modules\AgentRuntime\Contracts\{RunContext, RuntimeFailure, ToolCommand};
use FlexCrm\Modules\AgentRuntime\Application\Ports\DisclosureSanitizer;

final readonly class InvokeAgentToolAction
{
    public function __construct(
        private CanonicalToolRegistry $registry,
        private DualNarrowingAuthorizer $authorizer,
        private RunStateStore $runs,
        private BoundaryGuard $boundary,
        private ArgumentsFingerprint $fingerprints,
        private PiiToolArgumentDemasker $demasker,
        private ConfirmationGate $confirmations,
        private ToolExecutor $tools,
        private PiiMaskingGateway $pii,
        private DisclosureSanitizer $sanitizer,
    ) {}

    /** @return array<string, mixed> */
    public function execute(RunContext $run, string $name, #[\SensitiveParameter] string $json, string $key): array
    {
        $handler = $this->registry->resolve($name);
        $definition = $handler->definition();
        try {
            $this->authorizer->authorize($run, $definition);
        } catch (RuntimeFailure $error) {
            if ($error->reason === 'invalidated_policy_drift') {
                throw new RuntimeFailure(409, 'context_role_switched');
            }
            throw $error;
        }
        $run = $this->runs->active($run)->context;
        $arguments = $this->demasker->demask($run, $this->fingerprints->parse($json));
        $target = $handler->target($arguments);
        $grants = $this->authorizer->authorize($run, $definition, $target);
        $this->boundary->assertAllowed($this->runs->active($run), $definition, $grants);
        $command = new ToolCommand($run, $definition, $target, $arguments, $key, null, [$definition->capability]);
        if ($this->confirmations->required($command)) {
            return $this->confirmations->prepare($command, $handler);
        }

        return $this->pii->maskStructured($run, $this->sanitizer->structured($this->tools->call($command)));
    }
}
