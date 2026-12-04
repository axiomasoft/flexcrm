<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Infrastructure\Wire;

use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\McpHub\Contracts\McpCallContext;
use Illuminate\Support\Str;
use stdClass;

final readonly class McpWireClient
{
    public function __construct(private WireClient $client, private WireHeaderConfig $headers) {}

    public function call(
        McpCallContext $context,
        string $cell,
        WireOperation $operation,
        stdClass $body,
        ?string $idempotencyKey = null,
    ): WireResult
    {
        $identity = $context->principal->identity;
        $claims = [
            'account_id' => $identity->accountId,
            'incarnation' => $identity->incarnation,
            $this->headers->scopeIdClaim => $identity->companyId,
            $this->headers->scopeModeClaim => $identity->companyMode,
            'actor_id' => $identity->actorId,
            'active_role_id' => $identity->activeRoleId,
            'active_role_slug' => $identity->activeRoleSlug,
            'role_revision' => $identity->roleRevision,
            'policy_epoch' => $identity->policyEpoch,
            'access_epoch' => $identity->accessEpoch,
            'org_epoch' => $identity->orgEpoch,
            'issuer_cell' => 'ai',
            'audience_cell' => $cell,
            'issued_at_unix_ms' => (int) (new \DateTimeImmutable())->format('Uv'),
            'nonce' => bin2hex(random_bytes(16)),
            'hop_count' => 0,
        ];
        $receipt = $this->client->call(
            $operation,
            WireContext::fromClaims($claims, $this->headers, $operation->accountLevel),
            (string) Str::uuid7(),
            $idempotencyKey,
            json_encode($body, JSON_THROW_ON_ERROR),
            $context->traceparent,
            budget: WireDeadlineBudget::start($context->deadline->inboundMs, startedAtNs: $context->deadline->startedAtNs),
        );

        return $receipt->result;
    }
}
