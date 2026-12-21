<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Infrastructure\Wire;

use App\Tenancy\OrgScopeExtensionDecoder;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Data\Context\ExtensionRef;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Selection;
use Tenant\Data\Verification\BindingExpectation;
use Throwable;

/**
 * Early signed admission for CRM Workflows internal signing Wire endpoints:
 * - Files -> Workflows safe-access batch check (`workflows.signing.safe_access.check_batch`)
 * - Signing Simulator -> Workflows receipt callback (`workflows.signing.simulator.receipts`)
 */
final readonly class SigningWireAdmission
{
    public const string PATH = '/internal/v1/processes/signing/safe-access/check-batch';
    public const string OPERATION = 'workflows.signing.safe_access.check_batch';
    public const string SIMULATOR_RECEIPT_PATH = '/internal/v1/processes/signing/simulator/receipts';
    public const string SIMULATOR_RECEIPT_OPERATION = 'workflows.signing.simulator.receipts';
    public const string SIMULATOR_PRINCIPAL = 'signing-simulator';
    private const array ALLOWED_ACTIONS = ['read', 'verify', 'download'];

    public function __construct(
        private WireProtocol $protocol,
        private WireClient $client,
        private Factory $cache,
    ) {}

    public function admit(Request $request): Selection
    {
        $raw = new WireRequest($request->getRealMethod(), $request->getRequestUri(), $request->headers->all(), $request->getContent());
        try {
            $this->client->refuseInsideTransaction();
            if (!$request->isSecure()
                || $request->method() !== 'POST'
                || $raw->method !== 'POST'
                || strlen($raw->body) > 16384) {
                throw self::denied();
            }

            // Classify path BEFORE reading tenant route cache
            $operation = match ($raw->path) {
                self::PATH => new WireOperation(self::OPERATION, 'POST', self::PATH, mutation: false),
                self::SIMULATOR_RECEIPT_PATH => new WireOperation(self::SIMULATOR_RECEIPT_OPERATION, 'POST', self::SIMULATOR_RECEIPT_PATH, mutation: true),
                default => throw self::denied(),
            };

            $call = $this->protocol->verifyRequest($raw, $operation);
            $ctx = $call->context;

            if ($operation->name === self::OPERATION) {
                if ($ctx->issuerCell !== 'files'
                    || $ctx->audienceCell !== 'crm'
                    || $ctx->scopeMode !== ScopeMode::Scoped
                    || !$ctx->scopeId
                    || !$ctx->activeRoleId
                    || !$ctx->activeRoleSlug
                    || !in_array($call->payload()->action ?? null, self::ALLOWED_ACTIONS, true)) {
                    throw self::denied();
                }
            } else {
                if ($ctx->issuerCell !== self::SIMULATOR_PRINCIPAL
                    || $ctx->audienceCell !== 'crm'
                    || $ctx->scopeMode !== ScopeMode::Scoped
                    || !$ctx->scopeId) {
                    throw self::denied();
                }
            }

            $record = $this->cache->store('central')->get('tenant-route:v1:'.$ctx->accountId);
            if (($record['state'] ?? null) !== 'active'
                || ($record['resource_ref'] ?? null) !== 'account:'.$ctx->accountId
                || ($record['incarnation'] ?? null) !== $ctx->incarnation
                || !is_string($record['route_revision'] ?? null)) {
                throw self::denied();
            }

            $scope = new ExtensionRef(OrgScopeExtensionDecoder::TYPE, OrgScopeExtensionDecoder::VERSION, true, [
                'companyId' => $ctx->scopeId,
                'companyMode' => $ctx->scopeMode->value,
                'activeRoleId' => $ctx->activeRoleId,
                'activeRoleSlug' => $ctx->activeRoleSlug,
                'orgEpoch' => (string) $ctx->orgEpoch,
                'actorId' => $ctx->actorId,
            ]);
            $request->attributes->set(WireCall::class, $call);

            return Selection::tenant(
                new IsolationIdentity('account', $ctx->accountId),
                new ProfileRef('laravel-pg-database', 1),
                [$scope],
                new BindingExpectation($record['resource_ref'], $ctx->incarnation, $record['route_revision']),
            );
        } catch (Throwable $e) {
            $error = $e instanceof WireError
                ? $e
                : new WireError('signing_authority_unavailable', 503, 'Signing authority unavailable.', true);
            $result = $this->protocol->rejectRequest($raw, $error);

            throw new HttpResponseException(new Response($result->body, $result->status, $result->headers + ['Cache-Control' => 'no-store']));
        }
    }

    private static function denied(): WireError
    {
        return new WireError('signing_scope_denied', 403, 'The signed signing-safe request is denied.');
    }
}
