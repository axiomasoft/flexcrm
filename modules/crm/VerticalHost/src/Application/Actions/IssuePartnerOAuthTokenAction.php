<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Actions;

use Closure;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'vertical_host.partner_oauth.issue_token',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    transactional: false,
    defaultTimeoutMs: 2000,
    summary: 'Issue an OAuth 2.1 + PKCE S256 + RFC 8707 scoped access token bound to service_principal_id (Zero Token Passthrough).',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/vertical-host/partner-oauth/token', successStatus: 200)]
#[ExposeWire(path: '/internal/v1/vertical-host/partner-oauth/token', allowedCallers: ['crm', 'ai'], mutation: true)]
#[RequiresPermission(permissionKey: 'vertical_host.apps.view')]
final readonly class IssuePartnerOAuthTokenAction
{
    /**
     * @param Closure(
     *   OperationContext,
     *   string,
     *   string,
     *   string,
     *   string,
     *   string,
     *   list<string>,
     *   bool,
     *   list<string>,
     *   list<string>,
     *   ?array<string, mixed>
     * ): array{
     *   access_token: string,
     *   token_type: string,
     *   expires_in: int,
     *   resource: string,
     *   service_principal_id: string,
     *   granted_scopes: list<string>,
     *   taint_mark: string,
     *   effective_hitl_policy: string,
     *   claims: array<string, mixed>
     * } $oauthTokenIssuer
     * @param ?Closure(OperationContext, string): array{
     *   actor_capabilities: list<string>,
     *   has_active_app_seat: bool,
     *   seat_allowed_scopes: list<string>,
     *   control_plane_dpa_attestation: ?array<string, mixed>
     * } $seatContextResolver
     */
    public function __construct(
        private Closure $oauthTokenIssuer,
        private ?Closure $seatContextResolver = null,
    ) {}

    #[\NoDiscard]
    public function execute(IssuePartnerOAuthTokenInput $input, OperationContext $ctx): IssuePartnerOAuthTokenOutput
    {
        $resolved = $this->seatContextResolver !== null
            ? ($this->seatContextResolver)($ctx, $input->appSlug)
            : [
                'actor_capabilities' => [],
                'has_active_app_seat' => false,
                'seat_allowed_scopes' => [],
                'control_plane_dpa_attestation' => null,
            ];

        $issued = ($this->oauthTokenIssuer)(
            $ctx,
            $input->appSlug,
            $input->resource,
            $input->codeChallenge,
            $input->codeChallengeMethod,
            $input->codeVerifier,
            $resolved['actor_capabilities'],
            $resolved['has_active_app_seat'],
            $resolved['seat_allowed_scopes'],
            $input->requestedScopes,
            $resolved['control_plane_dpa_attestation'] ?? null,
        );

        return new IssuePartnerOAuthTokenOutput(
            accessToken: $issued['access_token'],
            tokenType: $issued['token_type'],
            expiresIn: $issued['expires_in'],
            resource: $issued['resource'],
            servicePrincipalId: $issued['service_principal_id'],
            grantedScopes: $issued['granted_scopes'],
            taintMark: $issued['taint_mark'],
            effectiveHitlPolicy: $issued['effective_hitl_policy'],
        );
    }
}
