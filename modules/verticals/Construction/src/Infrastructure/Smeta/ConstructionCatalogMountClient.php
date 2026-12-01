<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Infrastructure\Smeta;

use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Jcs\JcsDigest;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;

final readonly class ConstructionCatalogMountClient
{
    public function __construct(private WireClient $wire, private JcsCanonicalizer $json) {}

    public function verify(WireContext $context, string $operationId, string $code, array $pin): bool
    {
        if ($context->issuerCell !== 'crm' || $context->audienceCell !== 'ai' || $context->companyId === null
            || $context->companyMode->isSystem()) {
            return false;
        }
        $payload = ['catalog_code' => $code, 'operation_id' => $operationId] + array_intersect_key($pin, array_flip([
            'remote_catalog_tenant_ulid', 'remote_catalog_kb_ulid', 'pinned_snapshot_ulid', 'manifest_digest',
        ]));
        $body = $this->json->canonicalize(json_encode($payload, JSON_THROW_ON_ERROR), true);
        $receipt = $this->wire->call(new WireOperation('ai.knowkit.verify_mount', 'POST', '/internal/v1/knowkit/catalogs/verify-mount'),
            $context, $operationId, JcsDigest::ofCanonical($body)->value, $body);
        $data = $receipt->result->data;

        return $receipt->result->outcome === WireOutcome::Applied && ($data->verified ?? null) === true
            && ($data->catalog_code ?? null) === $code && ($data->manifest_digest ?? null) === ($pin['manifest_digest'] ?? '');
    }
}
