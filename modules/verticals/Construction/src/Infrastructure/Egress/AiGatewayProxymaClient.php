<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Infrastructure\Egress;

use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Wire\Client\{CurlWireTransport, WireClient, WireDeadlineClass, WireTransportInterface};
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\{WireError, WireOperation, WireOutcome, WireProtocol};
use Illuminate\Database\DatabaseManager;

final readonly class AiGatewayProxymaClient
{
    private WireClient $wire;

    public function __construct(WireProtocol $protocol, private JcsCanonicalizer $json, DatabaseManager $connections,
        ?WireTransportInterface $transport = null)
    {
        $this->wire = new WireClient($protocol,
            $transport ?? new CurlWireTransport(['ai' => (string) config('verticals.ai_wire_origin')]),
            $connections->getConnections(...));
    }

    public function verify(WireContext $context, string $id, string $payload, string $signature): string
    {
        $result = $this->call($context, $id, 'verify-submission', self::package($payload, $signature));
        $thumbprint = $result['signature_cert_thumbprint'] ?? null;
        if (!is_string($thumbprint) || preg_match('/\A[0-9a-f]{64}\z/', $thumbprint) !== 1) {
            throw new WireError('submission_signature_unconfirmed', 502, 'The qualified signature could not be confirmed.');
        }
        return $thumbprint;
    }

    public function execute(WireContext $context, string $id, string $key, string $permit, string $payload, string $signature): string
    {
        $result = $this->call($context, $id, 'execute-submission', ['permit_id' => $permit] + self::package($payload, $signature), $key);
        return ($result['status'] ?? null) === 'sent' ? 'sent' : 'unknown_reconcile';
    }

    public function reconcile(WireContext $context, string $id, string $key, string $permit): string
    {
        $result = $this->call($context, $id, 'reconcile-submission', ['permit_id' => $permit], $key);
        return match ($result['status'] ?? null) {
            'reconciled_confirmed' => 'reconciled_confirmed',
            'reconciled_not_found' => 'reconciled_not_found',
            default => 'unknown_reconcile',
        };
    }

    private function call(WireContext $context, string $id, string $path, array $payload, ?string $key = null): array
    {
        if ($context->issuerCell !== 'crm' || $context->audienceCell !== 'ai' || $context->scopeId === null
            || $context->scopeMode !== ScopeMode::Scoped) {
            throw new WireError('tenant_scope_mismatch', 403, 'A CRM company Wire context is required.');
        }
        $body = $this->json->canonicalize(json_encode($payload, JSON_THROW_ON_ERROR), true);
        $operation = new WireOperation('ai.proxyma.'.str_replace('-', '_', $path), 'POST', '/internal/v1/proxyma/'.$path,
            mutation: $path === 'execute-submission' || $path === 'reconcile-submission');
        $result = $this->wire->call($operation, $context, $id, $key, $body, class: WireDeadlineClass::Sensitive)->result;
        if ($result->outcome !== WireOutcome::Applied || $result->status !== 200 || $result->data === null) {
            throw new WireError('construction_proxyma_unconfirmed', match ($result->outcome) {
                WireOutcome::Unknown => 503,
                WireOutcome::Applied => 502,
                WireOutcome::NotApplied => $result->status,
            },
                'The AI gateway could not confirm the Construction operation.');
        }
        return (array) $result->data;
    }

    private static function package(string $payload, string $signature): array
    {
        return ['payload_sha256' => hash('sha256', $payload),
            'payload_base64' => base64_encode($payload), 'signature_base64' => base64_encode($signature)];
    }
}
