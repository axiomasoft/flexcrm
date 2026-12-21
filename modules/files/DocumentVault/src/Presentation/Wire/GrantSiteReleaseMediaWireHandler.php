<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Wire;

use Closure;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResult;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\Operation;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

#[Operation(id: 'files.sites.release_media.grant', transactional: false, summary: 'Issue or verify a scoped public release media grant for a specific revision.')]
#[ExposeWire(path: '/internal/v1/files/sites/release-media/grant', allowedCallers: ['crm'], mutation: true)]
final readonly class GrantSiteReleaseMediaWireHandler
{
    public const string OPERATION_ID = 'files.sites.release_media.grant';
    public const string PATH = '/internal/v1/files/sites/release-media/grant';
    public const string REQUIRED_AUDIENCE = 'files';
    public const string ALLOWED_CALLER = 'crm';

    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    /**
     * @param (Closure(string, string, string): ?array{active: bool, digest: string, revoked?: bool})|null $revisionLookup
     */
    public function __construct(
        private ?WireProtocol $protocol = null,
        private ?Closure $revisionLookup = null,
    ) {}

    public static function operation(): WireOperation
    {
        return new WireOperation(self::OPERATION_ID, 'POST', self::PATH, mutation: true);
    }

    #[\NoDiscard]
    public function execute(Request $request): Response
    {
        if ($this->protocol === null) {
            return new Response(
                json_encode(['error_code' => 'files.wire_unconfigured', 'detail' => 'Wire protocol is not configured.'], JSON_THROW_ON_ERROR),
                503,
                ['Content-Type' => 'application/problem+json', 'Cache-Control' => 'no-store'],
            );
        }

        $headers = [];
        foreach ($request->headers->all() as $name => $values) {
            foreach ($values as $value) {
                if (!is_string($value)) {
                    return new Response('', 400, ['Cache-Control' => 'no-store']);
                }
                $headers[(string) $name][] = $value;
            }
        }

        $wire = new WireRequest($request->getRealMethod(), $request->getPathInfo(), $headers, $request->getContent());
        try {
            $call = $this->protocol->verifyRequest($wire, self::operation());
        } catch (WireError $error) {
            $reply = $this->protocol->rejectRequest($wire, $error);

            return new Response($reply->body, $reply->status, $reply->headers);
        }

        try {
            $decoded = json_decode($wire->body, true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($decoded)) {
                throw new WireError('invalid_payload', 422, 'Payload must be a JSON object.');
            }

            $result = $this->grant($decoded, [
                'caller' => self::ALLOWED_CALLER,
                'audience' => self::REQUIRED_AUDIENCE,
                'companyId' => $call->context->scopeId,
                'expiresAtUnixMs' => $call->context->issuedAtUnixMs + $call->admittedBudgetMs,
                'nowUnixMs' => (int) floor(microtime(true) * 1000),
            ]);

            $reply = $this->protocol->response($call, WireResult::applied((object) $result));
        } catch (WireError $error) {
            $reply = $this->protocol->response($call, $this->protocol->failure($error, $call->traceparent));
        }

        return new Response($reply->body, $reply->status, $reply->headers);
    }

    /**
     * Core grant verification & issuance logic.
     *
     * Rejects wrong audience, wrong caller, expired grant, company scope mismatch,
     * missing or revoked revision. Never returns raw private Files URLs.
     *
     * @param array<string, mixed> $payload
     * @param array{
     *   caller: string,
     *   audience: string,
     *   companyId: string,
     *   expiresAtUnixMs: int,
     *   nowUnixMs?: int
     * } $verifiedContext
     * @return array{
     *   status: string,
     *   grantId: string,
     *   publicCopyKey: string,
     *   siteRef: string,
     *   releaseOperationId: string,
     *   nodeId: string,
     *   revisionId: string,
     *   digest: string
     * }
     */
    public function grant(array $payload, array $verifiedContext): array
    {
        if (($verifiedContext['caller'] ?? '') !== self::ALLOWED_CALLER) {
            throw new WireError('caller_not_allowed', 403, 'Caller is not authorized for site release media grants.');
        }

        if (($verifiedContext['audience'] ?? '') !== self::REQUIRED_AUDIENCE) {
            throw new WireError('invalid_audience', 403, 'Grant audience does not match files.');
        }

        $nowUnixMs = $verifiedContext['nowUnixMs'] ?? (int) floor(microtime(true) * 1000);
        if (($verifiedContext['expiresAtUnixMs'] ?? 0) <= $nowUnixMs) {
            throw new WireError('grant_expired', 403, 'Site release media grant has expired.');
        }

        $siteRef = strtolower(trim((string) ($payload['siteRef'] ?? '')));
        $releaseOperationId = strtolower(trim((string) ($payload['releaseOperationId'] ?? '')));
        $nodeId = strtolower(trim((string) ($payload['nodeId'] ?? '')));
        $revisionId = strtolower(trim((string) ($payload['revisionId'] ?? '')));
        $requestedCompanyId = strtolower(trim((string) ($payload['companyId'] ?? '')));
        $verifiedCompanyId = strtolower(trim((string) ($verifiedContext['companyId'] ?? '')));

        foreach (['siteRef' => $siteRef, 'releaseOperationId' => $releaseOperationId, 'nodeId' => $nodeId, 'revisionId' => $revisionId] as $field => $value) {
            if (preg_match(self::UUID_PATTERN, $value) !== 1) {
                throw new WireError('invalid_input', 422, sprintf('Valid UUID is required for %s.', $field));
            }
        }

        if ($verifiedCompanyId === '' || ($requestedCompanyId !== '' && $requestedCompanyId !== $verifiedCompanyId)) {
            throw new WireError('company_scope_mismatch', 403, 'Company scope mismatch.');
        }

        $revision = $this->revisionLookup !== null
            ? ($this->revisionLookup)($verifiedCompanyId, $nodeId, $revisionId)
            : null;

        if ($revision === null) {
            throw new WireError('revision_not_found', 404, 'Requested media revision was not found in scope.');
        }

        if (($revision['revoked'] ?? false) === true || ($revision['active'] ?? false) !== true) {
            throw new WireError('media_grant_revoked', 403, 'Media revision grant is revoked or inactive.');
        }

        $digest = strtolower(trim((string) ($revision['digest'] ?? '')));
        if (preg_match('/\A[0-9a-f]{64}\z/', $digest) !== 1) {
            throw new WireError('invalid_revision_digest', 409, 'Media revision digest is invalid.');
        }

        $publicCopyKey = 'pub_'.substr(
            hash('sha256', implode('|', [$verifiedCompanyId, $siteRef, $releaseOperationId, $nodeId, $revisionId, $digest])),
            0,
            40,
        );

        $grantId = 'grt_'.substr(
            hash('sha256', implode('|', ['grant', $verifiedCompanyId, $siteRef, $releaseOperationId, $nodeId, $revisionId])),
            0,
            32,
        );

        return [
            'status' => 'granted',
            'grantId' => $grantId,
            'publicCopyKey' => $publicCopyKey,
            'siteRef' => $siteRef,
            'releaseOperationId' => $releaseOperationId,
            'nodeId' => $nodeId,
            'revisionId' => $revisionId,
            'digest' => $digest,
        ];
    }
}
