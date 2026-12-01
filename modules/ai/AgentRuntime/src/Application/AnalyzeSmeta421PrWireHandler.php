<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Application;

use Closure;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\AgentRuntime\Infrastructure\AgentHub\AgentHubSmetaClient;

final readonly class AnalyzeSmeta421PrWireHandler
{
    public function __construct(private AgentHubSmetaClient $agentHub) {}

    /**
     * Host ports receive the verified call. The metering port owns the
     * ControLLM reservation and local dispatch CAS and invokes the callback
     * only for the first authorized dispatch.
     */
    public function execute(WireCall $call, Closure $licensed, Closure $readSource, Closure $dispatchMetered): array
    {
        $context = $call->context;
        if ($context->issuerCell !== 'crm' || $context->audienceCell !== 'ai' || $context->companyId === null
            || $context->companyMode->isSystem() || !$licensed($context, 'vert.construction.smeta_ai')) {
            throw new WireError('smeta_not_licensed', 403, 'Estimate analysis is unavailable.');
        }
        $input = $call->payload();
        if (!is_string($input->source_ref ?? null) || !preg_match('~\Avaulter:[a-zA-Z0-9_:.\/-]{1,504}\z~', $input->source_ref)
            || !is_string($input->source_sha256 ?? null) || !preg_match('/\A[0-9a-f]{64}\z/', $input->source_sha256)) {
            throw new WireError('invalid_estimate_source', 422, 'An immutable estimate source is required.');
        }

        $source = $readSource($call, $input->source_ref);
        if (!is_string($source['bytes'] ?? null) || strlen($source['bytes']) > 52_428_800
            || !is_string($source['tenant_token'] ?? null) || !is_string($source['name'] ?? null)) {
            throw new WireError('invalid_estimate_source', 422, 'The estimate source is invalid or too large.');
        }
        if (!hash_equals($input->source_sha256, hash('sha256', $source['bytes']))) {
            throw new WireError('estimate_source_changed', 409, 'The estimate source changed.');
        }

        $result = $dispatchMetered($call, 'vert.construction.smeta_runs.monthly', function (string $effectKey) use ($call, $source): array {
            $receipt = $this->agentHub->submit($source['tenant_token'], $effectKey, $call->traceparent,
                $call->deadline, $source['name'], $source['bytes']);
            if (!is_string($receipt['job_id'] ?? null) || !preg_match('/\A[0-9a-f-]{36}\z/', $receipt['job_id'])) {
                throw new WireError('agenthub_unconfirmed', 503, 'AgentHub submission could not be confirmed.', true);
            }
            return ['agenthub_job_id' => $receipt['job_id']];
        });
        if (!is_string($result['agenthub_job_id'] ?? null) || !preg_match('/\A[0-9a-f-]{36}\z/', $result['agenthub_job_id'])) {
            throw new WireError('agenthub_unconfirmed', 503, 'AgentHub submission could not be confirmed.', true);
        }
        return ['agenthub_job_id' => $result['agenthub_job_id']];
    }
}
