<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\ModelTransports;

use FlexCrm\Modules\AgentRuntime\Contracts\{AiMeteringGateway, ModelBackend, RunContext, RuntimeFailure};
use FlexCrm\Modules\AgentRuntime\Infrastructure\ModelTransports\Anthropic\Transport;
use Illuminate\Contracts\Foundation\Application;

final readonly class ModelTransportRouter implements ModelBackend
{
    public function __construct(
        private Application $app,
        private AiMeteringGateway $metering,
        private CurlModelHttp $http,
        private ModelPayload $payloads,
        private ProviderReceipt $receipts,
    ) {}

    public function respond(RunContext $run, #[\SensitiveParameter] array $input, string $route): array
    {
        $config = $this->app['config'];
        $type = $config->get('agentools.host_bindings.model_dispatch');
        if (!is_string($type) || $type === ModelDispatchContext::class || !is_a($type, ModelDispatchContext::class, true)) {
            throw new RuntimeFailure(503, 'model_dispatch_unavailable');
        }
        $dispatch = $this->app->make($type)->current($run);
        $identity = $dispatch->identity;
        $principal = $run->initiator;
        $native = $dispatch->deployment === 'anthropic_native';
        if ($dispatch->runId !== $run->runId || $identity->accountId !== $principal->scope->accountId || $identity->incarnation !== $principal->scope->incarnation
            || $identity->companyId !== $principal->company() || $identity->actorId !== $principal->actor()
            || $identity->activeRoleId !== $principal->role() || $identity->policyEpoch !== $principal->policyEpoch
            || $identity->issuerCell !== 'ai' || $identity->audienceCell !== 'central' || $identity->companyMode->isSystem()
            || !in_array($dispatch->deployment, ['rf_local', 'agenthub', 'anthropic_native'], true)
            || !in_array($route, ['rf_local', 'default'], true)
            || (($route === 'rf_local' || $run->rfLocalOnly) && $dispatch->deployment !== 'rf_local')
            || ($dispatch->deployment !== 'rf_local' && !$dispatch->allowsMaskedEgress)
            || ($native !== str_starts_with($dispatch->model, 'claude-'))
            || !in_array($dispatch->operation, $native ? ['chat'] : ['chat', 'responses'], true)
            || $dispatch->deadline <= hrtime(true)) {
            throw new RuntimeFailure(403, 'model_route_denied');
        }

        $driver = $config->get('agentools.transports.'.$dispatch->deployment);
        if (!is_array($driver) || ($driver['use_proxyma'] ?? null) !== false
            || !is_string($driver['endpoint'] ?? null) || !is_string($driver['api_key_file'] ?? null)) {
            throw new RuntimeFailure(503, 'invalid_model_endpoint');
        }
        $endpoint = new ProviderEndpoint($driver['endpoint'], $driver['api_key_file'], false, !$native);
        $deadline = min($dispatch->deadline, hrtime(true) + 120_000_000_000);
        $traceparent = ProviderEndpoint::traceparent($dispatch->traceparent);

        $result = [];
        $this->metering->dispatch($identity->claims(), $run->runId, $dispatch->reservation,
            function (string $intent, array $limits) use ($dispatch, $native, $endpoint, $input, $deadline, $traceparent, &$result): array {
                $payload = $this->payloads->encode($dispatch, $input, $limits['max_output_tokens']);
                $result = $native
                    ? (new Transport($this->http, $endpoint))->generate($payload, $traceparent, $deadline)
                    : (new OpenAiCompatibleTransport($this->http, $endpoint))->generate($dispatch->operation, $payload, $intent, $traceparent, $deadline);

                return $this->receipts->fromResponse($result, $limits, $native);
            });

        return $result;
    }
}
