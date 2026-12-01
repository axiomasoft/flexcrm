<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\Agentools;

use AgenToolsPlatform\Core\Models\{ContentPart, Deployment, EventKind, JsonObject, ModelEvent, ModelMessage, ModelRequest,
    ModelResponse, ModelTransport, OutputSchema, StructuredValue, ToolDefinition, ToolProposal};
use FlexCrm\Modules\AgentRuntime\Application\Ports\RunStateStore;
use FlexCrm\Modules\AgentRuntime\Application\Services\{CanonicalToolRegistry, DualNarrowingAuthorizer, PiiMaskingGateway};
use FlexCrm\Modules\AgentRuntime\Contracts\{AgentAccessAuthority, RunContext, RuntimeFailure};
use FlexCrm\Modules\AgentRuntime\Infrastructure\Security\EchoLeakOutputSanitizer;

final readonly class PiiMaskingModelTransport implements ModelTransport
{
    public function __construct(
        private RunContext $run,
        private RunStateStore $runs,
        private AgentAccessAuthority $authority,
        private PiiMaskingGateway $pii,
        private EchoLeakOutputSanitizer $output,
        private CanonicalToolRegistry $registry,
        private DualNarrowingAuthorizer $authorizer,
        private ModelTransport $standard,
        private ModelTransport $regional,
        private string $regionalDeployment,
    ) {}

    public function generate(ModelRequest $request, Deployment $deployment): ModelResponse
    {
        $run = $this->runs->active($this->run)->context;
        if ($request->invocationId->tenant->value !== $run->initiator->company() || !$this->authority->mayDeliver($run)) {
            throw new RuntimeFailure(409, 'context_role_switched');
        }
        $masked = $this->request($run, $request);
        $regional = $deployment->ref->value === $this->regionalDeployment && $deployment->region === 'ru';
        if (($run->rfLocalOnly || $this->pii->hasMappings($run)) && !$regional) {
            throw new RuntimeFailure(403, 'rf_model_required');
        }
        try {
            $response = ($regional ? $this->regional : $this->standard)->generate($masked, $deployment);
        } catch (\Throwable) {
            throw new RuntimeFailure(503, 'model_outcome_unknown');
        }
        if (!$this->authority->mayDeliver($run)) {
            throw new RuntimeFailure(409, 'context_role_switched');
        }

        return $this->response($run, $response);
    }

    public function stream(ModelRequest $request, Deployment $deployment): iterable
    {
        $response = $this->generate($request, $deployment);
        yield new ModelEvent($request->invocationId, 1, EventKind::Started);
        yield new ModelEvent($request->invocationId, 2, EventKind::Terminal, response: $response);
    }

    private function request(RunContext $run, ModelRequest $input): ModelRequest
    {
        if ($input->continuation !== null || $input->options !== []) {
            throw new RuntimeFailure(403, 'unprojected_model_input');
        }
        $messages = [];
        foreach ($input->messages as $message) {
            $messages[] = new ModelMessage($message->role, $this->parts($run, $message->parts), $message->proposalRef,
                $this->proposals($run, $message->proposals, false));
        }
        $tools = [];
        foreach ($input->tools as $tool) {
            $registered = $this->registry->resolve($tool->name)->definition();
            $this->authorizer->authorize($run, $registered);
            $tools[] = new ToolDefinition($tool->name, $this->pii->maskStructured($run, $tool->description),
                new JsonObject($this->pii->maskStructured($run, $tool->inputSchema->value)));
        }
        $schema = $input->outputSchema === null ? null : new OutputSchema($input->outputSchema->name,
            new JsonObject($this->pii->maskStructured($run, $input->outputSchema->schema->value)), $input->outputSchema->strict);

        return new ModelRequest($input->invocationId, $messages, $input->contextSnapshotRef, $input->contextSnapshotHash,
            $input->credentialRef, $input->deadline, $input->cancellation, $this->pii->maskStructured($run, $input->system),
            $this->pii->maskStructured($run, $input->policy), $tools, $schema, $input->generation);
    }

    private function response(RunContext $run, ModelResponse $input): ModelResponse
    {
        $value = $input->structured;
        $structured = match (true) {
            $value instanceof JsonObject => new JsonObject($this->safe($run, $value->value)),
            $value instanceof StructuredValue => new StructuredValue($this->safe($run, $value->value)),
            default => null,
        };

        return new ModelResponse($input->invocationId, $input->requestedDeployment, $input->actualDeployment, null,
            $input->finishReason, $this->parts($run, $input->parts, output: true), $this->proposals($run, $input->proposals, true),
            $structured, $input->refusal === null ? null : ($this->safe($run, $input->refusal) ?: '[redacted]'),
            $input->usage, $input->adapterVersion, $input->error, $input->partial, latencyMs: $input->latencyMs);
    }

    /** @param list<ContentPart> $parts
     *  @return list<ContentPart>
     */
    private function parts(RunContext $run, array $parts, bool $output = false): array
    {
        return array_map(function (ContentPart $part) use ($run, $output): ContentPart {
            $text = $part->text ?? throw new RuntimeFailure(403, 'unprojected_model_content');

            return ContentPart::text($output ? $this->safe($run, $text) : $this->pii->maskStructured($run, $text));
        }, $parts);
    }

    /** @param list<ToolProposal> $proposals
     *  @return list<ToolProposal>
     */
    private function proposals(RunContext $run, array $proposals, bool $output): array
    {
        return array_map(function (ToolProposal $proposal) use ($run, $output): ToolProposal {
            $tool = $this->registry->resolve($proposal->tool)->definition();
            $this->authorizer->authorize($run, $tool);
            $value = $proposal->arguments->value;

            return new ToolProposal($proposal->invocationId, $proposal->providerProposalRef, $tool->name,
                new JsonObject($output ? $this->safe($run, $value) : $this->pii->maskStructured($run, $value)));
        }, $proposals);
    }

    private function safe(RunContext $run, #[\SensitiveParameter] mixed $value): mixed
    {
        return $this->pii->maskStructured($run, $this->output->structured($value));
    }
}
