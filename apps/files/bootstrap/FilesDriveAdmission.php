<?php

declare(strict_types=1);

namespace FlexCrm\Files;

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
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesWireReceiver;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Exceptions\Context\ContextDenied;
use Throwable;
use WeakReference;

final readonly class FilesDriveAdmission
{
    private const string ENDPOINT = '/internal/v1/access/files-drive-admission';

    public function __construct(private Application $app, private JcsCanonicalizer $jcs) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->getPathInfo() !== '/api/v1/drives' || $request->method() !== 'GET') {
            return $next($request);
        }

        try {
            $principal = $this->admit($request);
        } catch (Throwable) {
            return ContextRequestBoundaryMiddleware::renderTenancyFailure(new ContextDenied(), $request, 'urn:flexcrm:error:');
        }

        // Laravel rebinds the request when dispatching to the router.
        $auth = $this->app->make('auth');
        $previousAuth = $auth->userResolver();
        $previousUser = $request->getUserResolver();
        $previousScope = $request->attributes->get(ScopeContext::class);
        $previousPrincipal = $request->attributes->get(FilesDrivePrincipal::class);
        $resolve = static fn ($guard = null) => $guard === null ? $principal : null;
        try {
            $request->attributes->set(ScopeContext::class, $principal->scope);
            $request->attributes->set(FilesDrivePrincipal::class, $principal);
            $auth->resolveUsersUsing($resolve);
            $request->setUserResolver($resolve);

            return $next($request);
        } finally {
            $auth->resolveUsersUsing($previousAuth);
            $request->setUserResolver($previousUser);
            foreach ([ScopeContext::class => $previousScope, FilesDrivePrincipal::class => $previousPrincipal] as $key => $previous) {
                if ($previous === null) {
                    $request->attributes->remove($key);
                } else {
                    $request->attributes->set($key, $previous);
                }
            }
        }
    }

    private function admit(Request $request): FilesDrivePrincipal
    {
        $budget = WireDeadlineBudget::start(3000);
        foreach ($this->app->make('db')->getConnections() as $connection) {
            if (TransactionState::isOpen($connection)) {
                throw new ContextDenied();
            }
        }
        $tenant = FilesHttpTenantResolver::deployedBinding($this->app);
        $company = $request->header('FlexCrm-Company-Id');
        $role = $request->header('FlexCrm-Active-Role');
        if ($tenant === null || $tenant->resourceRef !== 'account:'.$tenant->accountId
            || $request->getRealMethod() !== 'GET' || $request->getContent() !== ''
            || explode('?', $request->getRequestUri(), 2)[0] !== '/api/v1/drives'
            || count($request->headers->all('Authorization')) !== 1
            || count($request->headers->all('FlexCrm-Company-Id')) !== 1
            || count($request->headers->all('FlexCrm-Active-Role')) !== 1
            || !UuidV7::isValid($company) || !UuidV7::isValid($role)
            || preg_match('/\ABearer ([a-zA-Z0-9._-]{1,16384})\z/', (string) $request->header('Authorization'), $auth) !== 1) {
            throw new ContextDenied();
        }

        $keys = new MountedWireKeys(new FileSecrets(FilesWireReceiver::keyDirectory($this->app)));
        $issued = (int) (microtime(true) * 1000);
        $nonce = bin2hex(random_bytes(32));
        $queryHash = hash('sha256', (string) $request->server->get('QUERY_STRING'));
        $body = $this->jcs->canonicalizeValue([
            'issuer' => 'files', 'audience' => 'crm', 'issued_ms' => $issued, 'expires_ms' => $issued + 3000,
            'nonce' => $nonce, 'credential_sha256' => hash('sha256', $auth[1]),
            'method' => 'GET', 'path' => '/api/v1/drives', 'query_sha256' => $queryHash,
            'request_sha256' => hash('sha256', "GET\n/api/v1/drives\n".$queryHash),
            'account_id' => $tenant->accountId, 'company_id' => $company, 'role_id' => $role,
            'resource_ref' => $tenant->resourceRef, 'incarnation' => $tenant->incarnation,
            'recovery_generation' => $tenant->recoveryGeneration,
        ], zeroFloat: true);
        $response = $this->transport()->send(new WireRequest('POST', self::ENDPOINT, [
            'Authorization' => $auth[0], 'Accept' => 'application/json', 'Content-Type' => 'application/json',
            'FlexCrm-Admission-Sig' => (new WireSigner($keys))->sign('files', "flexcrm:files-drive:challenge:v1\n".$body),
        ], $body), 'crm', $budget->outboundMs(WireDeadlineClass::Standard));

        $signatures = $response->headers['flexcrm-admission-sig'] ?? [];
        if ($response->status !== 200 || count($signatures) !== 1 || strlen($response->body) > 4096
            || $this->jcs->canonicalize($response->body, zeroFloat: true) !== $response->body) {
            throw new ContextDenied();
        }
        (new WireSignatureVerifier($keys))->verify('crm', $signatures[0], "flexcrm:files-drive:proof:v1\n".$response->body);
        $proof = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($proof) || count($proof) !== 8 || ($proof['issuer'] ?? null) !== 'crm'
            || ($proof['audience'] ?? null) !== 'files' || ($proof['capability'] ?? null) !== FilesDrivePrincipal::READ
            || ($proof['nonce'] ?? null) !== $nonce || ($proof['challenge_sha256'] ?? null) !== hash('sha256', $body)
            || !is_int($proof['expires_ms'] ?? null) || $proof['expires_ms'] > $issued + 3000
            || $proof['expires_ms'] <= microtime(true) * 1000 || !UuidV7::isValid($proof['actor_id'] ?? '')) {
            throw new ContextDenied();
        }
        $scope = new ScopeContext(
            gucPrefix: 'flexcrm', accountId: $tenant->accountId, incarnation: $tenant->incarnation,
            scopeId: $company, scopeMode: ScopeMode::Scoped, visibleScopeIds: [$company],
            actorId: $proof['actor_id'], activeRoleId: $role, searchPath: SchemaSearchPath::from(['files', 'ext']),
            scopeGucNoun: 'company', statementTimeoutMs: $budget->statementTimeoutMs(),
            binding: new TenantBindingExpectation($tenant->resourceRef, $tenant->incarnation, $tenant->recoveryGeneration),
        );

        return new FilesDrivePrincipal($scope, $proof['versions'], $this->app->make(TenantSqlGuard::class),
            WeakReference::create($request), $queryHash, $proof['expires_ms'], $budget);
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
