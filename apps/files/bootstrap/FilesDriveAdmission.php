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
use FlexCrm\Modules\DocumentVault\Contracts\BlobReader;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\DetachedVaultDownload;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesWireReceiver;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\EnforceAppSeat;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Enums\ContextKind;
use Tenant\Exceptions\Context\ContextDenied;
use Throwable;
use WeakReference;

final readonly class FilesDriveAdmission
{
    private const string ENDPOINT = '/internal/v1/access/files-drive-admission';

    public function __construct(private Application $app, private JcsCanonicalizer $jcs) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (self::capability($request->method(), $request->getPathInfo()) === null) {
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
        $attributes = [ScopeContext::class => $principal->scope, FilesDrivePrincipal::class => $principal];
        if ($principal->seatPoolEpoch !== null) {
            $attributes += ['flexcrm.policy_epoch' => $principal->versions['policy_epoch'],
                EnforceAppSeat::ATTR_SEAT_ACTIVE => true, EnforceAppSeat::ATTR_LICENSED_SLOTS => ['plan:base']];
        }
        $previous = [];
        foreach ($attributes as $name => $value) {
            $previous[$name] = $request->attributes->get($name);
        }
        $resolve = static fn ($guard = null) => $guard === null ? $principal : null;
        try {
            foreach ($attributes as $name => $value) {
                $request->attributes->set($name, $value);
            }
            $auth->resolveUsersUsing($resolve);
            $request->setUserResolver($resolve);

            $response = $next($request);
            if (!$response instanceof DetachedVaultDownload) {
                return $response;
            }
            try {
                if ($this->app->make(TenantRuntime::class)->current()->kind !== ContextKind::Missing) {
                    throw new ContextDenied();
                }
                foreach ($this->app->make('db')->getConnections() as $connection) {
                    if (TransactionState::isOpen($connection)) {
                        throw new ContextDenied();
                    }
                }

                return $response->detach($request, $principal, $this->app->make(BlobReader::class));
            } catch (ContextDenied) {
                return ContextRequestBoundaryMiddleware::renderTenancyFailure(new ContextDenied(), $request, 'urn:flexcrm:error:');
            }
        } finally {
            $auth->resolveUsersUsing($previousAuth);
            $request->setUserResolver($previousUser);
            foreach ($previous as $key => $old) {
                if ($old === null) {
                    $request->attributes->remove($key);
                } else {
                    $request->attributes->set($key, $old);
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
        $method = $request->method();
        $path = $request->getPathInfo();
        $capability = self::capability($method, $path);
        $upload = self::isUpload($method, $path);
        if ($tenant === null || $tenant->resourceRef !== 'account:'.$tenant->accountId
            || $capability === null || $request->getRealMethod() !== $method
            || ($method === 'GET' && $request->getContent() !== '')
            || ((!$upload || $method !== 'PATCH') && strlen($request->getContent()) > 8192)
            || explode('?', $request->getRequestUri(), 2)[0] !== $path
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
        $contentHash = $upload && $method === 'PATCH' ? self::binaryHash($request) : hash('sha256', $request->getContent());
        $mutationHeaderHash = $method !== 'GET' ? self::mutationHeaderHash($request) : null;
        if ($method !== 'GET' && $mutationHeaderHash === null) {
            throw new ContextDenied();
        }
        $challenge = [
            'issuer' => 'files', 'audience' => 'crm', 'issued_ms' => $issued, 'expires_ms' => $issued + 3000,
            'nonce' => $nonce, 'credential_sha256' => hash('sha256', $auth[1]),
            'method' => $method, 'path' => $path, 'query_sha256' => $queryHash,
            'request_sha256' => hash('sha256', $method."\n".$path."\n".$queryHash.($method === 'GET' ? '' : "\n".$contentHash)
                .($method !== 'GET' ? "\n".$mutationHeaderHash : '')),
            'account_id' => $tenant->accountId, 'company_id' => $company, 'role_id' => $role,
            'resource_ref' => $tenant->resourceRef, 'incarnation' => $tenant->incarnation,
            'recovery_generation' => $tenant->recoveryGeneration,
        ];
        if ($method !== 'GET') {
            $challenge['content_sha256'] = $contentHash;
        }
        if ($method !== 'GET') {
            $challenge['headers_sha256'] = $mutationHeaderHash;
        }
        $body = $this->jcs->canonicalizeValue($challenge, zeroFloat: true);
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
        $hasCreatePreview = is_array($proof) && array_key_exists('can_create', $proof);
        if (!is_array($proof) || count($proof) !== ($upload ? 9 : 8) + ($hasCreatePreview ? 1 : 0)
            || ($hasCreatePreview && (!self::isCreatePreview($method, $path) || !is_bool($proof['can_create'])))
            || ($proof['issuer'] ?? null) !== 'crm'
            || ($proof['audience'] ?? null) !== 'files' || ($proof['capability'] ?? null) !== $capability
            || ($proof['nonce'] ?? null) !== $nonce || ($proof['challenge_sha256'] ?? null) !== hash('sha256', $body)
            || !is_int($proof['expires_ms'] ?? null) || $proof['expires_ms'] > $issued + 3000
            || $proof['expires_ms'] <= microtime(true) * 1000 || !UuidV7::isValid($proof['actor_id'] ?? '')) {
            throw new ContextDenied();
        }
        $versions = $proof['versions'] ?? [];
        $legacy = $method === 'GET' && $path === '/api/v1/drives';
        if (!is_array($versions) || count($versions) !== ($legacy ? 8 : 10)
            || (!$legacy && (!is_string($versions['role_slug'] ?? null) || $versions['role_slug'] === ''))) {
            throw new ContextDenied();
        }
        $epochs = [];
        foreach ($legacy ? [] : ['role_revision', 'policy_epoch', 'access_epoch', 'org_epoch'] as $name) {
            if (!is_int($versions[$name] ?? null) || $versions[$name] < 1) {
                throw new ContextDenied();
            }
            $epochs['flexcrm.'.$name] = (string) $versions[$name];
        }
        $pool = null;
        if ($upload) {
            $seat = $proof['seat'] ?? null;
            if (!is_array($seat) || count($seat) !== 4 || ($seat['slot'] ?? null) !== 'plan:base'
                || ($seat['active'] ?? null) !== true || ($seat['policy_epoch'] ?? null) !== $versions['policy_epoch']
                || !is_int($seat['pool_epoch'] ?? null) || $seat['pool_epoch'] < 1) {
                throw new ContextDenied();
            }
            $pool = $seat['pool_epoch'];
        }
        $scope = new ScopeContext(
            gucPrefix: 'flexcrm', accountId: $tenant->accountId, incarnation: $tenant->incarnation,
            scopeId: $company, scopeMode: ScopeMode::Scoped, visibleScopeIds: [$company],
            actorId: $proof['actor_id'], activeRoleId: $role, searchPath: SchemaSearchPath::from(['files', 'ext']),
            extensionGucs: $epochs, activeRoleSlug: $legacy ? null : $versions['role_slug'],
            scopeGucNoun: 'company', statementTimeoutMs: $budget->statementTimeoutMs(),
            binding: new TenantBindingExpectation($tenant->resourceRef, $tenant->incarnation, $tenant->recoveryGeneration),
        );

        return new FilesDrivePrincipal($scope, $versions, $this->app->make(TenantSqlGuard::class),
            WeakReference::create($request), $queryHash, $proof['expires_ms'], $budget, $capability, $method, $path, $contentHash, $mutationHeaderHash, $pool, $proof['can_create'] ?? false);
    }

    public static function capability(string $method, string $path): ?string
    {
        $uuid = '[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}';
        if ($method === 'GET' && (in_array($path, ['/api/v1/drives', '/api/v1/files/drive-page', '/api/v1/files/recent'], true)
            || preg_match("#\\A/api/vaulter/v1/(?:drives/$uuid/(?:nodes|search|starred)|nodes/$uuid|files/$uuid/download)\\z#D", $path))) {
            return FilesDrivePrincipal::READ;
        }
        if (($method === 'POST' && preg_match("#\\A/api/v1/files/nodes/$uuid/record-view\\z#D", $path))
            || (in_array($method, ['PUT', 'DELETE'], true) && preg_match("#\\A/api/vaulter/v1/nodes/$uuid/star\\z#D", $path))) {
            return FilesDrivePrincipal::PERSONAL;
        }
        if (self::isUpload($method, $path) || ($method === 'POST' && preg_match("#\\A/api/vaulter/v1/drives/$uuid/folders\\z#D", $path))
            || ($method === 'PATCH' && preg_match("#\\A/api/vaulter/v1/nodes/$uuid\\z#D", $path))) {
            return FilesDrivePrincipal::WRITE;
        }

        return null;
    }

    public static function isCreatePreview(string $method, string $path): bool
    {
        return $method === 'GET' && preg_match('#\A/api/vaulter/v1/nodes/[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z#D', $path) === 1;
    }

    public static function isUpload(string $method, string $path): bool
    {
        return ($method === 'POST' && in_array($path, ['/api/v1/files/uploads/tus', '/api/v1/files/uploads/complete'], true))
            || (in_array($method, ['HEAD', 'PATCH'], true) && preg_match('#\A/api/v1/files/uploads/tus/[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z#D', $path) === 1);
    }

    public static function mutationHeaderHash(Request $request): ?string
    {
        $headers = [];
        foreach (['Content-Type', 'Tus-Resumable', 'Upload-Length', 'Upload-Offset', 'Idempotency-Key', 'If-Match'] as $name) {
            if (count($request->headers->all($name)) > 1) {
                return null;
            }
            $headers[$name] = $request->headers->get($name);
        }

        return hash('sha256', json_encode($headers, JSON_THROW_ON_ERROR));
    }

    private static function binaryHash(Request $request): string
    {
        $stream = $request->getContent(true);
        if (!is_resource($stream)) {
            throw new ContextDenied();
        }
        try {
            $hash = hash_init('sha256');
            if (hash_update_stream($hash, $stream, 8_388_609) > 8_388_608) {
                throw new ContextDenied();
            }

            return hash_final($hash);
        } finally {
            rewind($stream);
        }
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
