<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Infrastructure\Smeta;

use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Jcs\JcsDigest;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;

final readonly class AiGatewaySmetaWireClient
{
    public function __construct(private WireClient $wire, private JcsCanonicalizer $json) {}

    public function analyze(WireContext $context, string $operationId, array $source): array
    {
        return $this->call($context, $operationId, 'analyze_smeta_421pr', 'analyze-smeta-421pr', $source);
    }

    public function propose(WireContext $context, string $operationId, array $plan): array
    {
        return $this->call($context, $operationId, 'propose_smeta_repair', 'propose-smeta-repair', $plan);
    }

    private function call(WireContext $context, string $id, string $name, string $path, array $payload): array
    {
        if ($context->issuerCell !== 'crm' || $context->audienceCell !== 'ai' || $context->companyId === null
            || $context->companyMode->isSystem()) {
            throw new WireError('tenant_scope_mismatch', 403, 'Invalid Smeta Wire context.');
        }
        $body = $this->json->canonicalize(json_encode(['operation_id' => $id] + $payload, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), true);
        $receipt = $this->wire->call(new WireOperation('ai.construction_ai.'.$name, 'POST', '/internal/v1/construction-ai/'.$path),
            $context, $id, JcsDigest::ofCanonical($body)->value, $body);
        if ($receipt->result->outcome !== WireOutcome::Applied || $receipt->result->data === null) {
            throw new WireError('smeta_ai_unconfirmed', 503, 'Smeta AI operation could not be confirmed.', true);
        }
        $expected = $name === 'analyze_smeta_421pr' ? 202 : 200;
        if ($receipt->result->status !== $expected) {
            throw new WireError('smeta_ai_unconfirmed', 503, 'Unexpected Smeta AI receipt status.', true);
        }
        return (array) $receipt->result->data;
    }
}
