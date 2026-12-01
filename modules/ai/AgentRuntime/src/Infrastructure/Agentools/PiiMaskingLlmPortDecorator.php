<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\Agentools;

use AgenTools\Contracts\LlmPort;
use FlexCrm\Modules\AgentRuntime\Application\Ports\RunStateStore;
use FlexCrm\Modules\AgentRuntime\Application\Services\{CanonicalToolRegistry, DualNarrowingAuthorizer, PiiMaskingGateway};
use FlexCrm\Modules\AgentRuntime\Contracts\{AgentAccessAuthority, ModelBackend, RunContext, RuntimeFailure};
use FlexCrm\Modules\AgentRuntime\Domain\Integrity;
use FlexCrm\Modules\AgentRuntime\Infrastructure\Security\EchoLeakOutputSanitizer;

final readonly class PiiMaskingLlmPortDecorator implements LlmPort
{
    public function __construct(
        private RunContext $run,
        private RunStateStore $runs,
        private AgentAccessAuthority $authority,
        private PiiMaskingGateway $pii,
        private EchoLeakOutputSanitizer $output,
        private ContextDataEnvelope $context,
        private CanonicalToolRegistry $registry,
        private DualNarrowingAuthorizer $authorizer,
        private ModelBackend $backend,
    ) {}

    public function respond(#[\SensitiveParameter] array $input): array
    {
        $run = $this->runs->active($this->run)->context;
        if (!$this->authority->mayDeliver($run)) {
            throw new RuntimeFailure(409, 'context_role_switched');
        }
        $sources = [];
        foreach ($input['context_data'] ?? [] as $source) {
            if (!is_array($source) || !is_string($source['content'] ?? null)) {
                throw new RuntimeFailure(400, 'invalid_untrusted_context');
            }
            $sources[] = ['content' => $source['content'], 'integrity' => Integrity::ExternalUntrusted];
        }
        if (array_diff(array_keys($input), ['system', 'policy', 'messages', 'context_data', 'tools', 'output_schema']) !== []) {
            throw new RuntimeFailure(400, 'invalid_model_input');
        }
        foreach ($input['tools'] ?? [] as $entry) {
            if (!is_array($entry) || !is_string($entry['name'] ?? null)) {
                throw new RuntimeFailure(403, 'tool_unavailable');
            }
            $tool = $this->registry->resolve($entry['name'])->definition();
            $this->authorizer->authorize($run, $tool);
        }
        $request = $this->pii->maskStructured($run, array_diff_key($input, ['context_data' => true]));
        $request['context_data'] = $this->context->wrap($run, $sources);
        $route = $run->rfLocalOnly || $this->pii->hasMappings($run) ? 'rf_local' : 'default';
        try {
            $result = $this->backend->respond($run, $request, $route);
        } catch (RuntimeFailure $e) {
            throw $e;
        } catch (\Throwable) {
            throw new RuntimeFailure(503, 'model_outcome_unknown');
        }
        if (!$this->authority->mayDeliver($run)) {
            throw new RuntimeFailure(409, 'context_role_switched');
        }

        return $this->pii->maskStructured($run, $this->output->structured($result));
    }
}
