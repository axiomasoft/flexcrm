<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tenancy;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Wire\Client\CurlWireTransport;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Client\WireDeadlineClass;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Signing\WireSignatureVerifier;
use FlexChassis\Wire\Signing\WireSigner;
use FlexChassis\Wire\WireRequest;
use Illuminate\Http\Request;
use Tenant\Exceptions\Context\ContextDenied;

/** Exchange a single request-bound challenge with the configured authorization authority. */
final readonly class CellAdmissionExchange
{
    public function __construct(
        private JcsCanonicalizer $jcs,
        private string $domain,
        private string $signatureHeader,
        private string $authority,
        private string $scopeNoun,
        private string|false $origin,
        private string|false $ca,
        private bool $local,
    ) {}

    public static function fingerprint(Request $request): array
    {
        $parts = [
            'method' => $request->getRealMethod(), 'path' => $request->getPathInfo(),
            'query_sha256' => hash('sha256', (string) $request->server->get('QUERY_STRING')),
            'body_sha256' => hash('sha256', $request->getContent()),
            'if_match_sha256' => hash('sha256', json_encode($request->headers->all('If-Match'), JSON_THROW_ON_ERROR)),
            'idempotency_key_sha256' => hash('sha256', json_encode($request->headers->all('Idempotency-Key'), JSON_THROW_ON_ERROR)),
        ];

        return $parts + ['request_sha256' => hash('sha256', implode("\n", $parts))];
    }

    public function verify(
        Request $request, CellTenantBinding $tenant, string $issuer, string $endpoint, string $dir,
        string $permission, WireDeadlineBudget $budget, bool $additionalPermissions = false,
    ): array {
        $authority = $this->authority;
        $scope = $request->header($this->domain.'-'.ucfirst($this->scopeNoun).'-Id');
        $role = $request->header($this->domain.'-Active-Role');
        $authorization = $request->header('Authorization');
        $keys = new MountedWireKeys(new FileSecrets($dir));
        $issued = (int) (microtime(true) * 1000);
        $nonce = bin2hex(random_bytes(32));
        $fingerprint = self::fingerprint($request);
        $body = $this->jcs->canonicalizeValue($fingerprint + [
            'issuer' => $issuer, 'audience' => $authority, 'issued_ms' => $issued, 'expires_ms' => $issued + 3000,
            'nonce' => $nonce, 'credential_sha256' => hash('sha256', substr($authorization, 7)),
            'account_id' => $tenant->accountId, $this->scopeNoun.'_id' => $scope, 'role_id' => $role,
            'resource_ref' => $tenant->resourceRef, 'incarnation' => $tenant->incarnation,
            'recovery_generation' => $tenant->recoveryGeneration,
        ], zeroFloat: true);
        $response = $this->transport()->send(new WireRequest('POST', $endpoint, [
            'Authorization' => $authorization, 'Accept' => 'application/json', 'Content-Type' => 'application/json',
            $this->signatureHeader => (new WireSigner($keys))->sign($issuer, "{$this->domain}:{$issuer}:challenge:v1\n".$body),
        ], $body), $authority, $budget->outboundMs(WireDeadlineClass::Standard));

        $signatures = $response->headers[strtolower($this->signatureHeader)] ?? [];
        if ($response->status !== 200 || count($signatures) !== 1 || strlen($response->body) > 4096
            || $this->jcs->canonicalize($response->body, zeroFloat: true) !== $response->body) {
            throw new ContextDenied();
        }
        (new WireSignatureVerifier($keys))->verify($authority, $signatures[0], "{$this->domain}:{$issuer}:proof:v1\n".$response->body);
        $proof = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($proof) || count($proof) !== ($additionalPermissions ? 10 : 9) || ($proof['issuer'] ?? null) !== $authority
            || ($proof['audience'] ?? null) !== $issuer || ($proof['permission'] ?? null) !== $permission
            || !preg_match('/\A[a-z][a-z0-9_]{1,63}\z/', $proof['active_role_slug'] ?? '')
            || ($proof['nonce'] ?? null) !== $nonce || ($proof['challenge_sha256'] ?? null) !== hash('sha256', $body)
            || !is_int($proof['expires_ms'] ?? null) || $proof['expires_ms'] > $issued + 3000
            || $proof['expires_ms'] <= microtime(true) * 1000 || !UuidV7::isValid($proof['actor_id'] ?? '')) {
            throw new ContextDenied();
        }

        return $proof;
    }

    private function transport(): CurlWireTransport
    {
        $origin = $this->origin;
        $ca = $this->ca;
        $isLocalHttp = $this->local
            && is_string($origin)
            && preg_match('#\Ahttp://(?:'.preg_quote($this->authority, '#').'-http|127\.0\.0\.1|localhost)(?::[0-9]{1,5})?\z#', $origin) === 1;
        if (!$isLocalHttp && (!is_string($origin) || preg_match('#\Ahttps://[a-zA-Z0-9.-]+(?::[0-9]{1,5})?\z#', $origin) !== 1
            || !is_string($ca) || !str_starts_with($ca, '/') || !is_file($ca))) {
            throw new ContextDenied();
        }

        // CurlWireTransport pins the peer, verifies the hostname and disallows proxies and redirects.
        return new CurlWireTransport([$this->authority => $origin],
            caFile: $isLocalHttp ? null : $ca, maxResponseBytes: 4096);
    }
}
