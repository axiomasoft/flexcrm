<?php

declare(strict_types=1);

namespace FlexCrm\Messenger;

use Closure;
use CurlHandle;
use FlexChassis\Kernel\Database\TransactionState;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Http\ContextRequestBoundaryMiddleware;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Wire\Client\CurlWireTransport;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Client\WireDeadlineClass;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Signing\WireSignatureVerifier;
use FlexChassis\Wire\Signing\WireSigner;
use FlexChassis\Wire\WireRequest;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Exceptions\Context\ContextDenied;
use Throwable;
use WeakReference;

final readonly class MessengerAdmission
{
    private const string ENDPOINT = '/internal/v1/access/messenger-admission';

    public function __construct(private Application $app, private JcsCanonicalizer $jcs) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->getPathInfo() !== '/api/v1/comms/channels' || $request->method() !== 'GET'
            || !$request->headers->has('Authorization')) {
            return $next($request);
        }

        try {
            if ($this->app->bound(MessengerAdmissionProof::class) || $request->attributes->has(MessengerAccess::class)) {
                throw new ContextDenied();
            }
            $proof = $this->admit($request);
        } catch (Throwable) {
            return ContextRequestBoundaryMiddleware::renderTenancyFailure(new ContextDenied(), $request, 'urn:flexcrm:error:');
        }

        try {
            $this->app->instance(MessengerAdmissionProof::class, $proof);
            $request->attributes->set(MessengerAccess::class, $proof->access);

            return $next($request);
        } finally {
            $request->attributes->remove(MessengerAccess::class);
            $this->app->forgetInstance(MessengerAdmissionProof::class);
        }
    }

    private function admit(Request $request): MessengerAdmissionProof
    {
        $budget = WireDeadlineBudget::start(3000);
        foreach ($this->app->make('db')->getConnections() as $connection) {
            if (TransactionState::isOpen($connection)) {
                throw new ContextDenied();
            }
        }
        $tenant = MessengerHttpTenantResolver::deployedBinding($this->app);
        $company = $request->header('FlexCrm-Company-Id');
        $role = $request->header('FlexCrm-Active-Role');
        if ($tenant === null || $tenant->resourceRef !== 'account:'.$tenant->accountId
            || $request->getRealMethod() !== 'GET' || $request->getContent() !== ''
            || explode('?', $request->getRequestUri(), 2)[0] !== $request->getPathInfo()
            || count($request->headers->all('If-Match')) > 1 || count($request->headers->all('Idempotency-Key')) > 1
            || count($request->headers->all('Authorization')) !== 1
            || count($request->headers->all('FlexCrm-Company-Id')) !== 1
            || count($request->headers->all('FlexCrm-Active-Role')) !== 1
            || !UuidV7::isValid($company) || !UuidV7::isValid($role)
            || preg_match('/\ABearer ([a-zA-Z0-9._-]{1,16384})\z/', (string) $request->header('Authorization'), $auth) !== 1) {
            throw new ContextDenied();
        }

        $dir = $this->app['config']->get('messenger.wire_key_directory');
        if (!is_string($dir) || $dir === '') {
            $dir = (string) (getenv('MESSENGER_WIRE_KEY_DIR') ?: getenv('COMMS_WIRE_KEY_DIR') ?: '/run/secrets/messenger/wire');
        }
        $keys = new MountedWireKeys(new FileSecrets($dir));
        $issued = (int) (microtime(true) * 1000);
        $nonce = bin2hex(random_bytes(32));
        $fingerprint = MessengerAdmissionProof::fingerprint($request);
        $body = $this->jcs->canonicalizeValue($fingerprint + [
            'issuer' => 'messenger', 'audience' => 'crm', 'issued_ms' => $issued, 'expires_ms' => $issued + 3000,
            'nonce' => $nonce, 'credential_sha256' => hash('sha256', $auth[1]),
            'account_id' => $tenant->accountId, 'company_id' => $company, 'role_id' => $role,
            'resource_ref' => $tenant->resourceRef, 'incarnation' => $tenant->incarnation,
            'recovery_generation' => $tenant->recoveryGeneration,
        ], zeroFloat: true);
        $response = $this->transport()->send(new WireRequest('POST', self::ENDPOINT, [
            'Authorization' => $auth[0], 'Accept' => 'application/json', 'Content-Type' => 'application/json',
            'FlexCrm-Admission-Sig' => (new WireSigner($keys))->sign('messenger', "flexcrm:messenger:challenge:v1\n".$body),
        ], $body), 'crm', $budget->outboundMs(WireDeadlineClass::Standard));

        $signatures = $response->headers['flexcrm-admission-sig'] ?? [];
        if ($response->status !== 200 || count($signatures) !== 1 || strlen($response->body) > 4096
            || $this->jcs->canonicalize($response->body, zeroFloat: true) !== $response->body) {
            throw new ContextDenied();
        }
        (new WireSignatureVerifier($keys))->verify('crm', $signatures[0], "flexcrm:messenger:proof:v1\n".$response->body);
        $proof = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($proof) || count($proof) !== 9 || ($proof['issuer'] ?? null) !== 'crm'
            || ($proof['audience'] ?? null) !== 'messenger' || ($proof['permission'] ?? null) !== 'messenger.channel.read'
            || !preg_match('/\A[a-z][a-z0-9_]{1,63}\z/', $proof['active_role_slug'] ?? '')
            || ($proof['nonce'] ?? null) !== $nonce || ($proof['challenge_sha256'] ?? null) !== hash('sha256', $body)
            || !is_int($proof['expires_ms'] ?? null) || $proof['expires_ms'] > $issued + 3000
            || $proof['expires_ms'] <= microtime(true) * 1000 || !UuidV7::isValid($proof['actor_id'] ?? '')) {
            throw new ContextDenied();
        }
        $scope = new ScopeContext(
            gucPrefix: 'flexcrm', accountId: $tenant->accountId, incarnation: $tenant->incarnation,
            scopeId: $company, scopeMode: ScopeMode::Scoped, visibleScopeIds: [$company],
            actorId: $proof['actor_id'], activeRoleId: $role, searchPath: SchemaSearchPath::from(['messenger', 'notifications', 'integration', 'ext']),
            extensionGucs: [
                'messenger.incarnation' => $tenant->incarnation,
                'messenger.recovery_generation' => $tenant->recoveryGeneration,
                'messenger.admission_permission' => $proof['permission'],
            ],
            activeRoleSlug: $proof['active_role_slug'], scopeGucNoun: 'company', statementTimeoutMs: $budget->statementTimeoutMs(),
            binding: new TenantBindingExpectation($tenant->resourceRef, $tenant->incarnation, $tenant->recoveryGeneration),
        );

        $access = new MessengerAccess($scope, false, ['comms.messenger.enabled', $proof['permission']]);

        return new MessengerAdmissionProof($access, $proof['permission'], $proof['versions'], $this->app->make(TenantSqlGuard::class),
            WeakReference::create($request), $fingerprint, hash('sha256', $auth[0]), $proof['expires_ms'], $budget);
    }

    private function transport(): CurlWireTransport
    {
        $origin = getenv('FLEXCRM_CRM_WIRE_ORIGIN');
        $ca = getenv('FLEXCRM_CRM_WIRE_CA');
        if (!is_string($origin) || preg_match('#\Ahttps://[a-zA-Z0-9.-]+(?::[0-9]{1,5})?\z#', $origin) !== 1
            || !is_string($ca) || !str_starts_with($ca, '/') || !is_file($ca)) {
            throw new ContextDenied();
        }

        // CurlWireTransport pins the peer, verifies the hostname and disallows proxies and redirects.
        return new CurlWireTransport(['crm' => $origin], static function (string $url) use ($ca): CurlHandle {
            $handle = curl_init($url);
            if (!$handle || !curl_setopt_array($handle, [CURLOPT_CAINFO => $ca, CURLOPT_MAXFILESIZE => 4096])) {
                throw new ContextDenied();
            }

            return $handle;
        });
    }
}
