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
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Signing\RedisNonceReplayStore;
use FlexCrm\Modules\DocumentTemplates\Presentation\Wire\ReadSealedSigningRevisionWireHandler;
use FlexCrm\Modules\DocumentVault\Presentation\Wire\ResolvePointerWireHandler;
use FlexCrm\Modules\DocumentVault\Presentation\Wire\RetainRevisionWireHandler;
use FlexCrm\Modules\DocumentVault\Contracts\BlobReader;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\DetachedVaultDownload;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesWireReceiver;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\EnforceAppSeat;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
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
            $path = $request->getPathInfo();
            $scope = null;
            if ($path === ReadSealedSigningRevisionWireHandler::PATH) {
                $protocol = FilesWireReceiver::protocol($this->app, requireReadReplayProtection: false);
                $wire = new WireRequest($request->getRealMethod(), $path, $request->headers->all(), $request->getContent());
                try {
                    $call = $protocol->verifyRequest($wire, ReadSealedSigningRevisionWireHandler::operation());
                    [$scope, $principal] = $this->admitSealedRevisionRead($request, $wire, $call);
                } catch (Throwable $failure) {
                    $error = $failure instanceof WireError ? $failure
                        : new WireError('invalid_sealed_revision_proof', 403, 'A verified Files admission is required.');
                    $reply = isset($call) ? $protocol->response($call, $protocol->failure($error, $call->traceparent))
                        : $protocol->rejectRequest($wire, $error);

                    return new Response($reply->body, $reply->status, $reply->headers + ['Cache-Control' => 'no-store']);
                }
            } elseif (in_array($path, [ResolvePointerWireHandler::PATH, RetainRevisionWireHandler::PATH], true)) {
                $protocol = FilesWireReceiver::protocol($this->app, requireReadReplayProtection: false);
                $wire = new WireRequest($request->getRealMethod(), $path, $request->headers->all(), $request->getContent());
                try {
                    $operation = $path === ResolvePointerWireHandler::PATH
                        ? ResolvePointerWireHandler::operation() : RetainRevisionWireHandler::operation();
                    $call = $protocol->verifyRequest($wire, $operation);
                    ResolvePointerWireHandler::validate($call);
                    $principal = $this->admitPointer($request, $wire, $call);
                    $scope = $principal->scope;
                } catch (Throwable $failure) {
                    $error = $failure instanceof WireError ? $failure
                        : new WireError('invalid_pointer_proof', 403, 'A verified Files admission is required.');
                    $reply = isset($call) ? $protocol->response($call, $protocol->failure($error, $call->traceparent))
                        : $protocol->rejectRequest($wire, $error);

                    return new Response($reply->body, $reply->status, $reply->headers);
                }
            } else {
                $principal = $this->admit($request);
                $scope = $principal->scope;
            }
        } catch (Throwable) {
            return ContextRequestBoundaryMiddleware::renderTenancyFailure(new ContextDenied(), $request, 'urn:flexcrm:error:');
        }

        // Laravel rebinds the request when dispatching to the router.
        $auth = $this->app->make('auth');
        $previousAuth = $auth->userResolver();
        $previousUser = $request->getUserResolver();
        $attributes = [ScopeContext::class => $scope];
        if ($principal instanceof FilesDrivePrincipal) {
            $attributes[FilesDrivePrincipal::class] = $principal;
            if ($principal->seatPoolEpoch !== null) {
                $attributes += ['flexcrm.policy_epoch' => $principal->versions['policy_epoch'],
                    EnforceAppSeat::ATTR_SEAT_ACTIVE => true, EnforceAppSeat::ATTR_LICENSED_SLOTS => ['plan:base']];
            }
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
            if (!$response instanceof DetachedVaultDownload || !$principal instanceof FilesDrivePrincipal) {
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

    /** @return array{ScopeContext, Authenticatable&Authorizable} */
    private function admitSealedRevisionRead(Request $request, WireRequest $wire, WireCall $call): array
    {
        $tenant = FilesHttpTenantResolver::deployedBinding($this->app);
        $context = $call->context;
        if (!$request->isSecure() || $request->method() !== 'POST' || $request->getRequestUri() !== $wire->path
            || $request->headers->has('Authorization') || $request->headers->has('FlexCrm-Company-Id')
            || $request->headers->has('FlexCrm-Active-Role') || $request->query() !== []
            || $context->issuerCell !== 'crm' || $context->audienceCell !== 'files'
            || $context->scopeMode !== ScopeMode::Scoped || $context->scopeId === null
            || $context->actorId === null || $context->activeRoleId === null
            || !is_string($context->activeRoleSlug) || $context->activeRoleSlug === ''
            || min($context->roleRevision, $context->policyEpoch, $context->accessEpoch, $context->orgEpoch) < 1
            || $tenant === null || $tenant->accountId !== $context->accountId || $tenant->incarnation !== $context->incarnation
            || $tenant->resourceRef !== 'account:'.$context->accountId) {
            throw new ContextDenied();
        }
        foreach ($this->app->make('db')->getConnections() as $connection) {
            if (TransactionState::isOpen($connection)) {
                throw new ContextDenied();
            }
        }
        $expires = $context->issuedAtUnixMs + $call->admittedBudgetMs;
        $remaining = min($call->deadline->remainingMs(), $expires - (int) (microtime(true) * 1000));
        WireDeadlineBudget::admitInbound($remaining);
        $budget = WireDeadlineBudget::start($remaining);
        $redis = $this->app->make('redis')->connection('central')->client();
        if (!(new RedisNonceReplayStore($redis))->claimOnce('files:'.$context->issuerCell, $context->nonce, WireSignatureVerifier::NONCE_TTL_MS)) {
            throw new WireError('replay_detected', 409, 'Wire nonce has already been consumed.');
        }
        $epochs = [
            'flexcrm.role_revision' => (string) $context->roleRevision,
            'flexcrm.policy_epoch' => (string) $context->policyEpoch,
            'flexcrm.access_epoch' => (string) $context->accessEpoch,
            'flexcrm.org_epoch' => (string) $context->orgEpoch,
        ];
        $scope = new ScopeContext(
            gucPrefix: 'flexcrm', accountId: $tenant->accountId, incarnation: $tenant->incarnation,
            scopeId: $context->scopeId, scopeMode: ScopeMode::Scoped, visibleScopeIds: [$context->scopeId],
            actorId: $context->actorId, activeRoleId: $context->activeRoleId, searchPath: SchemaSearchPath::from(['files', 'ext']),
            extensionGucs: $epochs, activeRoleSlug: $context->activeRoleSlug,
            scopeGucNoun: 'company', statementTimeoutMs: $budget->statementTimeoutMs(),
            binding: new TenantBindingExpectation($tenant->resourceRef, $tenant->incarnation, $tenant->recoveryGeneration),
        );
        $principal = new readonly class($scope->actorId) implements Authenticatable, Authorizable {
            public function __construct(private string $actorId) {}
            public function can($abilities, $arguments = []): bool { return false; }
            public function getAuthIdentifierName(): string { return 'id'; }
            public function getAuthIdentifier(): string { return $this->actorId; }
            public function getAuthPasswordName(): string { return ''; }
            public function getAuthPassword(): string { return ''; }
            public function getRememberTokenName(): string { return ''; }
            public function getRememberToken(): ?string { return null; }
            public function setRememberToken($value): never { throw new ContextDenied(); }
        };

        return [$scope, $principal];
    }

    /** Check the independent CRM proof against this exact Wire call before entering the tenant. */
    private function admitPointer(Request $request, WireRequest $wire, WireCall $call): FilesDrivePrincipal
    {
        $tenant = FilesHttpTenantResolver::deployedBinding($this->app);
        $context = $call->context;
        $retain = $call->operation->mutation;
        $capability = $retain ? FilesDrivePrincipal::WRITE : FilesDrivePrincipal::READ;
        $encoded = $wire->header('FlexCrm-Admission');
        if (!$request->isSecure() || $request->method() !== 'POST' || $request->getRequestUri() !== $wire->path
            || $request->headers->has('Authorization') || $request->headers->has('FlexCrm-Company-Id')
            || $request->headers->has('FlexCrm-Active-Role') || $request->query() !== []
            || $tenant === null || $tenant->accountId !== $context->accountId || $tenant->incarnation !== $context->incarnation
            || $tenant->resourceRef !== 'account:'.$context->accountId || !is_string($encoded) || strlen($encoded) > 5500) {
            throw new ContextDenied();
        }
        foreach ($this->app->make('db')->getConnections() as $connection) {
            if (TransactionState::isOpen($connection)) {
                throw new ContextDenied();
            }
        }
        $body = sodium_base642bin($encoded, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        if (strlen($body) > 4096 || $this->jcs->canonicalize($body, zeroFloat: true) !== $body) {
            throw new ContextDenied();
        }
        $keys = new MountedWireKeys(new FileSecrets(FilesWireReceiver::keyDirectory($this->app)));
        (new WireSignatureVerifier($keys))->verify('crm', $wire->header('FlexCrm-Admission-Sig') ?? '',
            "flexcrm:files-drive:wire-proof:v1\n".$body);
        $proof = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        $hash = hash('sha256', implode("\n", [$wire->path, $wire->header('FlexCrm-Context'),
            $wire->header('FlexCrm-Context-Sig'), $call->operationId]));
        $versions = $proof['versions'] ?? null;
        if (!is_array($proof) || count($proof) !== ($retain ? 9 : 8) || ($proof['issuer'] ?? null) !== 'crm'
            || ($proof['audience'] ?? null) !== 'files' || ($proof['capability'] ?? null) !== $capability
            || ($proof['wire_sha256'] ?? null) !== $hash || ($proof['actor_id'] ?? null) !== $context->actorId
            || ($proof['recovery_generation'] ?? null) !== $tenant->recoveryGeneration
            || !is_int($proof['expires_ms'] ?? null) || $proof['expires_ms'] > $context->issuedAtUnixMs + 3000
            || !is_array($versions) || ($versions['role_slug'] ?? null) !== $context->activeRoleSlug
            || ($versions['role_revision'] ?? null) !== $context->roleRevision || ($versions['policy_epoch'] ?? null) !== $context->policyEpoch
            || ($versions['access_epoch'] ?? null) !== $context->accessEpoch || ($versions['org_epoch'] ?? null) !== $context->orgEpoch) {
            throw new ContextDenied();
        }
        $seat = $proof['seat'] ?? null;
        if ($retain && (!is_array($seat) || count($seat) !== 4 || ($seat['slot'] ?? null) !== 'plan:base'
            || ($seat['active'] ?? null) !== true || ($seat['policy_epoch'] ?? null) !== $context->policyEpoch
            || !is_int($seat['pool_epoch'] ?? null) || $seat['pool_epoch'] < 1)) {
            throw new ContextDenied();
        }
        $expires = min($proof['expires_ms'], $context->issuedAtUnixMs + $call->admittedBudgetMs);
        $remaining = min($call->deadline->remainingMs(), $expires - (int) (microtime(true) * 1000));
        WireDeadlineBudget::admitInbound($remaining);
        $budget = WireDeadlineBudget::start($remaining);
        $redis = $this->app->make('redis')->connection('central')->client();
        if (!(new RedisNonceReplayStore($redis))->claimOnce('files:'.$context->issuerCell, $context->nonce, WireSignatureVerifier::NONCE_TTL_MS)) {
            throw new WireError('replay_detected', 409, 'Wire nonce has already been consumed.');
        }
        $epochs = [];
        foreach (['role_revision', 'policy_epoch', 'access_epoch', 'org_epoch'] as $name) {
            $epochs['flexcrm.'.$name] = (string) $versions[$name];
        }
        $scope = new ScopeContext(
            gucPrefix: 'flexcrm', accountId: $tenant->accountId, incarnation: $tenant->incarnation,
            scopeId: $context->scopeId, scopeMode: ScopeMode::Scoped, visibleScopeIds: [$context->scopeId],
            actorId: $context->actorId, activeRoleId: $context->activeRoleId, searchPath: SchemaSearchPath::from(['files', 'ext']),
            extensionGucs: $epochs, activeRoleSlug: $context->activeRoleSlug,
            scopeGucNoun: 'company', statementTimeoutMs: $budget->statementTimeoutMs(),
            binding: new TenantBindingExpectation($tenant->resourceRef, $tenant->incarnation, $tenant->recoveryGeneration),
        );

        return new FilesDrivePrincipal($scope, $versions, $this->app->make(TenantSqlGuard::class), WeakReference::create($request),
            hash('sha256', ''), $expires, $budget, $capability, 'POST', $wire->path, hash('sha256', $wire->body),
            self::mutationHeaderHash($request) ?? throw new ContextDenied(), $seat['pool_epoch'] ?? null,
            pointerHeaders: self::pointerHeaders($request));
    }

    public static function pointerHeaders(Request $request): string
    {
        $headers = [];
        foreach (['FlexCrm-Admission', 'FlexCrm-Admission-Sig', 'FlexCrm-Context', 'FlexCrm-Context-Sig',
            'FlexCrm-Operation-Id', 'FlexCrm-Company-Id', 'FlexCrm-Active-Role', 'Authorization'] as $name) {
            $headers[$name] = $request->headers->all($name);
        }

        return hash('sha256', json_encode($headers, JSON_THROW_ON_ERROR));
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
        $needsSeat = self::requiresSeat($method, $path);
        if ($tenant === null || $tenant->resourceRef !== 'account:'.$tenant->accountId
            || $capability === null || $request->getRealMethod() !== $method
            || ($method === 'GET' && $request->getContent() !== '')
            || ((!$upload || $method !== 'PATCH') && strlen($request->getContent()) > (self::editorRead($method, $path) || self::editorWrite($method, $path) ? 1_048_576 : 8192))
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
        $sections = self::validateNewQuery($request, $method, $path);
        self::validateNewBody($request, $method, $path);
        $revision = self::isRevisionUpload($method, $path) || self::isDocxImport($method, $path) ? self::stageRevision($request, self::isDocxImport($method, $path)) : null;
        $queryHash = hash('sha256', (string) $request->server->get('QUERY_STRING'));
        $contentHash = $revision['digest'] ?? ($upload && $method === 'PATCH' ? self::binaryHash($request) : hash('sha256', $request->getContent()));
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
        if ($sections !== null) {
            $challenge['inspector_sections'] = $sections;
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
        $wireObject = json_decode($response->body, false, flags: JSON_THROW_ON_ERROR);
        $documentWrite = self::isDocumentToken($method, $path)
            && ($proof['capability'] ?? null) === FilesDrivePrincipal::WRITE;
        if ($documentWrite) {
            $capability = FilesDrivePrincipal::WRITE;
            $needsSeat = true;
        }
        $hasCreatePreview = is_array($proof) && array_key_exists('can_create', $proof);
        $hasCreateProjection = is_array($proof) && array_key_exists('create_projection', $proof);
        $hasInspectorHints = is_array($proof) && array_key_exists('inspector_hints', $proof);
        if (!is_array($proof) || count($proof) !== ($needsSeat ? 9 : 8) + ($hasCreatePreview ? 1 : 0) + ($hasInspectorHints ? 1 : 0) + ($hasCreateProjection ? 1 : 0)
            || ($hasInspectorHints && (!self::isInspector($method, $path) || !is_array($wireObject->inspector_hints ?? null)
                || !FilesDrivePrincipal::validInspectorHints($proof['inspector_hints'])))
            || ($hasCreatePreview && (!self::isCreatePreview($method, $path) || !is_bool($proof['can_create'])))
            || ($hasCreateProjection && ($hasCreatePreview || !self::isCreateProjection($method, $path) || !is_bool($proof['create_projection'])))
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
        if ($needsSeat) {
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

        $hints = $hasInspectorHints ? $proof['inspector_hints']
            : array_values(array_intersect(FilesDrivePrincipal::INSPECTOR_READ_HINTS, $sections ?? []));

        return new FilesDrivePrincipal($scope, $versions, $this->app->make(TenantSqlGuard::class),
            WeakReference::create($request), $queryHash, $proof['expires_ms'], $budget, $capability, $method, $path, $contentHash, $mutationHeaderHash, $pool, $proof['can_create'] ?? false, $revision, $hints, $proof['create_projection'] ?? false);
    }

    public static function capability(string $method, string $path): ?string
    {
        $uuid = '[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}';
        if (self::editorRead($method, $path)) {
            return FilesDrivePrincipal::READ;
        }
        if (self::editorWrite($method, $path)) {
            return FilesDrivePrincipal::WRITE;
        }
        if ($method === 'POST' && ($path === ResolvePointerWireHandler::PATH
            || $path === ReadSealedSigningRevisionWireHandler::PATH
            || preg_match("#\\A/api/v1/files/nodes/$uuid/resolve-pointer\\z#D", $path)
            || preg_match("#\\A/api/v1/files/signing/safe/$uuid/download-grant\\z#D", $path))) {
            return FilesDrivePrincipal::READ;
        }
        if ($method === 'GET' && ($path === '/api/v1/files/signing/safe'
            || preg_match("#\\A/api/v1/files/signing/safe/$uuid\\z#D", $path)
            || preg_match('#\A/api/v1/files/merge/plans/[A-Za-z0-9._-]{1,128}\z#D', $path))) {
            return FilesDrivePrincipal::READ;
        }
        if ($method === 'POST' && ($path === '/api/v1/files/merge/preview'
            || preg_match('#\A/api/v1/files/merge/plans/[A-Za-z0-9._-]{1,128}/commit\z#D', $path))) {
            return FilesDrivePrincipal::WRITE;
        }
        if ($method === 'POST' && preg_match("#\\A/api/v1/templates/jobs/$uuid/seal\\z#D", $path)) {
            return FilesDrivePrincipal::WRITE;
        }
        if ($method === 'GET' && preg_match("#\\A/(?:api/v1/files/nodes/$uuid/inspector|api/vaulter/v1/(?:drives/$uuid/trash|nodes/$uuid/(?:grants|shares|abilities)|files/$uuid/revisions(?:/$uuid/download)?))\\z#D", $path)) {
            return FilesDrivePrincipal::READ;
        }
        if (($method === 'POST' && preg_match("#\\A/api/vaulter/v1/nodes/$uuid/shares\\z#D", $path))
            || ($method === 'DELETE' && preg_match("#\\A/api/vaulter/v1/nodes/$uuid/shares/$uuid\\z#D", $path))) {
            return FilesDrivePrincipal::PUBLISH;
        }
        if (self::newWrite($method, $path)) {
            return FilesDrivePrincipal::WRITE;
        }
        if ($method === 'GET' && (in_array($path, ['/api/v1/drives', '/api/v1/files/drive-page', '/api/v1/files/recent'], true)
            || preg_match("#\\A/api/vaulter/v1/(?:drives/$uuid/(?:nodes|search|starred)|nodes/$uuid|files/$uuid/download)\\z#D", $path))) {
            return FilesDrivePrincipal::READ;
        }
        if (($method === 'POST' && preg_match("#\\A/api/v1/files/nodes/$uuid/record-view\\z#D", $path))
            || (in_array($method, ['PUT', 'DELETE'], true) && preg_match("#\\A/api/vaulter/v1/nodes/$uuid/star\\z#D", $path))) {
            return FilesDrivePrincipal::PERSONAL;
        }
        if (self::isUpload($method, $path) || ($method === 'POST' && ($path === '/api/v1/drives' || preg_match("#\\A/api/vaulter/v1/drives/$uuid/folders\\z#D", $path)))
            || ($method === 'PATCH' && preg_match("#\\A/api/vaulter/v1/nodes/$uuid\\z#D", $path))) {
            return FilesDrivePrincipal::WRITE;
        }

        return null;
    }

    public static function isInspector(string $method, string $path): bool
    {
        return $method === 'GET' && preg_match('#\A/api/v1/files/nodes/[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}/inspector\z#D', $path) === 1;
    }

    private static function isAbilities(string $method, string $path): bool
    {
        return $method === 'GET' && preg_match('#\A/api/vaulter/v1/nodes/[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}/abilities\z#D', $path) === 1;
    }

    public static function isDocumentToken(string $method, string $path): bool
    {
        return $method === 'POST' && preg_match('#\A/api/v1/docs/[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}/collab-token\z#D', $path) === 1;
    }

    private static function editorRead(string $method, string $path): bool
    {
        $uuid = '[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}';

        return ($method === 'GET' && preg_match("#\\A/(?:api/v1/docs/$uuid/(?:revision-state|history-edits|revision-pins|comments|docx/jobs/$uuid(?:/artifact)?|ai/(?:providers|sessions(?:/$uuid(?:/rules)?)?))|api/v1/sheets/$uuid/projection|api/vaulter/v1/documents/$uuid/revisions(?:/$uuid)?)\\z#D", $path) === 1)
            || self::isDocumentToken($method, $path)
            || ($method === 'POST' && preg_match("#\\A/api/v1/docs/$uuid/docx/export\\z#D", $path) === 1);
    }

    private static function editorWrite(string $method, string $path): bool
    {
        $uuid = '[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}';
        $msgId = '[A-Za-z0-9._:-]{1,128}';

        return ($method === 'POST' && preg_match("#\\A/(?:api/v1/docs/$uuid/(?:comments|docx/import|ai/sessions(?:/$uuid/(?:archive|unarchive|rules|messages|proposals/$msgId/(?:confirm|reject)))?)|api/v1/sheets/$uuid/(?:commands|collab-token)|api/vaulter/v1/drives/$uuid/documents)\\z#D", $path) === 1)
            || ($method === 'PATCH' && preg_match("#\\A/api/v1/docs/$uuid/ai/sessions/$uuid(?:/rules/$uuid)?\\z#D", $path) === 1)
            || ($method === 'DELETE' && preg_match("#\\A/api/v1/docs/$uuid/ai/sessions/$uuid(?:/rules/$uuid)?\\z#D", $path) === 1)
            || ($method === 'PUT' && preg_match("#\\A/api/v1/docs/$uuid/(?:comments/$uuid/resolution|revision-pins/$uuid)\\z#D", $path) === 1);
    }

    private static function newWrite(string $method, string $path): bool
    {
        $uuid = '[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}';

        return ($method === 'POST' && $path === RetainRevisionWireHandler::PATH)
            || ($method === 'PATCH' && preg_match("#\\A/api/vaulter/v1/(?:files|documents)/$uuid/revisions/$uuid\\z#D", $path) === 1)
            || ($method === 'POST' && preg_match("#\\A/(?:api/v1/files/nodes/$uuid/(?:move-preview|move-confirmed)|api/vaulter/v1/(?:nodes/$uuid/(?:copy|trash|restore|grants)|files/$uuid/revisions(?:/$uuid/restore)?))\\z#D", $path) === 1)
            || ($method === 'DELETE' && preg_match("#\\A/api/vaulter/v1/nodes/$uuid/grants/$uuid\\z#D", $path) === 1);
    }

    private static function requiresSeat(string $method, string $path): bool
    {
        return ($method === 'POST' && $path === '/api/v1/drives')
            || self::isUpload($method, $path) || self::newWrite($method, $path) || self::editorWrite($method, $path)
            || self::capability($method, $path) === FilesDrivePrincipal::PUBLISH;
    }

    public static function isCreateProjection(string $method, string $path): bool
    {
        $uuid = '[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}';
        if ($method === 'GET') {
            return in_array($path, ['/api/v1/files/drive-page', '/api/v1/files/recent'], true)
                || preg_match("#\\A/(?:api/v1/files/nodes/$uuid/inspector|api/vaulter/v1/(?:drives/$uuid/(?:nodes|search|starred|trash)|nodes/$uuid/abilities))\\z#D", $path) === 1;
        }

        return ($method === 'POST' && preg_match("#\\A/(?:api/v1/files/nodes/$uuid/(?:move-preview|move-confirmed)|api/vaulter/v1/(?:drives/$uuid/folders|nodes/$uuid/(?:copy|trash|restore)|files/$uuid/revisions(?:/$uuid/restore)?))\\z#D", $path) === 1)
            || ($method === 'PATCH' && preg_match("#\\A/api/vaulter/v1/nodes/$uuid\\z#D", $path) === 1)
            || (in_array($method, ['PUT', 'DELETE'], true) && preg_match("#\\A/api/vaulter/v1/nodes/$uuid/star\\z#D", $path) === 1);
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

    public static function isDocxImport(string $method, string $path): bool
    {
        return $method === 'POST' && preg_match('#\A/api/v1/docs/[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}/docx/import\z#D', $path) === 1;
    }

    public static function isDocumentCreate(string $method, string $path): bool
    {
        return $method === 'POST' && preg_match('#\A/api/vaulter/v1/drives/[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}/documents\z#D', $path) === 1;
    }

    public static function isRevisionUpload(string $method, string $path): bool
    {
        return $method === 'POST' && preg_match('#\A/api/vaulter/v1/files/[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}/revisions\z#D', $path) === 1;
    }

    /** @return ?list<string> Signed inspector projection, when applicable. */
    public static function validateNewQuery(Request $request, string $method, string $path): ?array
    {
        if (self::editorRead($method, $path) || self::editorWrite($method, $path)) {
            self::validateEditorQuery($request, $method, $path);

            return null;
        }
        if (str_ends_with($path, '/resolve-pointer') && ($request->query() !== [] || (string) $request->server->get('QUERY_STRING') !== '')) {
            throw new ContextDenied();
        }
        if (self::isAbilities($method, $path)) {
            if ($request->query() !== [] || (string) $request->server->get('QUERY_STRING') !== ''
                || $request->request->all() !== [] || $request->files->all() !== [] || $request->getContent() !== '') {
                throw new ContextDenied();
            }

            return null;
        }
        $inspector = self::isInspector($method, $path);
        $list = $method === 'GET' && preg_match('#/(?:trash|revisions|grants|shares)\z#D', $path);
        $historical = $method === 'GET' && str_contains($path, '/revisions/') && str_ends_with($path, '/download');
        $mutation = self::newWrite($method, $path) || self::capability($method, $path) === FilesDrivePrincipal::PUBLISH;
        if (!$inspector && !$list && !$historical && !$mutation) {
            return null;
        }
        $query = $request->query();
        $rawQuery = (string) $request->server->get('QUERY_STRING');
        parse_str($rawQuery, $signedQuery);
        $seen = [];
        foreach ($rawQuery === '' ? [] : explode('&', $rawQuery) as $parameter) {
            $name = urldecode(explode('=', $parameter, 2)[0]);
            if ($inspector && $name === 'sections[]') {
                continue;
            }
            if (isset($seen[$name]) || !preg_match('/\A(?:cursor|per_page|sections\[[0-5]\])\z/', $name)) {
                throw new ContextDenied();
            }
            $seen[$name] = true;
        }
        if ($query !== $signedQuery) {
            throw new ContextDenied();
        }
        $cursor = $query['cursor'] ?? null;
        if ($cursor !== null) {
            if (!is_string($cursor)) {
                throw new ContextDenied();
            }
            $urlSafe = $inspector || str_ends_with($path, '/revisions');
            if ($urlSafe) {
                if (!preg_match($inspector ? '/\A[A-Za-z0-9_-]{1,4096}\z/' : '/\A[A-Za-z0-9_-]{1,2048}\z/', $cursor)) {
                    throw new ContextDenied();
                }
            } elseif (strlen($cursor) > 2048 || $cursor === '' || ($decoded = base64_decode($cursor, true)) === false
                || base64_encode($decoded) !== $cursor) {
                throw new ContextDenied();
            }
        }
        if ($inspector) {
            $sections = $query['sections'] ?? ['properties', 'access'];
            if (array_diff(array_keys($query), ['sections', 'cursor']) || !is_array($sections)
                || !array_is_list($sections) || !$sections
                || !array_all($sections, static fn ($section) => in_array($section, ['properties', 'access', 'activity', 'grants', 'shares', 'preview'], true))
                || count(array_unique($sections)) !== count($sections)
                || ($cursor !== null && !in_array('activity', $sections, true))) {
                throw new ContextDenied();
            }

            return $sections;
        }
        if ($list) {
            $perPage = $query['per_page'] ?? '50';
            if (array_diff(array_keys($query), ['cursor', 'per_page']) || !is_string($perPage)
                || !preg_match('/\A[1-9][0-9]{0,2}\z/', $perPage) || (int) $perPage > 200) {
                throw new ContextDenied();
            }
        } elseif ($query !== []) {
            throw new ContextDenied();
        }

        return null;
    }

    private static function validateEditorQuery(Request $request, string $method, string $path): void
    {
        $raw = (string) $request->server->get('QUERY_STRING');
        parse_str($raw, $decoded);
        $query = $request->query();
        if ($query !== $decoded || ($method === 'GET' && ($request->getContent() !== '' || $request->request->all() !== [] || $request->files->all() !== []))) {
            throw new ContextDenied();
        }
        $keys = match (true) {
            $method !== 'GET' => [],
            str_ends_with($path, '/revision-state') => ['revisionId'],
            str_ends_with($path, '/history-edits') => ['toRevisionId', 'fromRevisionId'],
            str_ends_with($path, '/revision-pins') => ['limit', 'cursor'],
            str_ends_with($path, '/ai/sessions') => ['state', 'cursor', 'limit'],
            preg_match('#/ai/sessions/[0-9a-f-]{36}\z#D', $path) === 1 => ['before'],
            str_ends_with($path, '/comments') => ['limit', 'cursor'],
            str_ends_with($path, '/revisions') => ['per_page', 'cursor'],
            str_ends_with($path, '/projection') => ['sheet_id', 'range', 'limit'],
            default => [],
        };
        $seen = [];
        foreach ($raw === '' ? [] : explode('&', $raw) as $parameter) {
            $key = urldecode(explode('=', $parameter, 2)[0]);
            if (isset($seen[$key]) || !in_array($key, $keys, true)) {
                throw new ContextDenied();
            }
            $seen[$key] = true;
        }
        if (array_diff(array_keys($query), $keys) || !array_all($query, static fn ($value) => is_string($value))) {
            throw new ContextDenied();
        }
        if (str_contains($path, '/ai/') && (
            (isset($query['state']) && !in_array($query['state'], ['active', 'archived'], true))
            || (isset($query['cursor']) && !UuidV7::isValid($query['cursor']))
            || (isset($query['before']) && !preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/', $query['before']))
        )) {
            throw new ContextDenied();
        }
        if (isset($query['revisionId']) && !UuidV7::isValid($query['revisionId'])) {
            throw new ContextDenied();
        }
        if (str_ends_with($path, '/history-edits')
            && (!isset($query['toRevisionId']) || !UuidV7::isValid($query['toRevisionId'])
                || (isset($query['fromRevisionId']) && !UuidV7::isValid($query['fromRevisionId'])))) {
            throw new ContextDenied();
        }
        if (isset($query['cursor']) && !preg_match('/\A[A-Za-z0-9_+\/=-]{1,2048}\z/', $query['cursor'])) {
            throw new ContextDenied();
        }
        foreach (['limit', 'per_page'] as $name) {
            if (isset($query[$name]) && (!preg_match('/\A[1-9][0-9]{0,4}\z/', $query[$name])
                || (int) $query[$name] > (str_ends_with($path, '/projection') ? 10000 : 200))) {
                throw new ContextDenied();
            }
        }
        if (str_ends_with($path, '/projection')
            && (!isset($query['sheet_id'], $query['range']) || strlen($query['sheet_id']) > 255 || $query['sheet_id'] === ''
                || !preg_match('/\A[A-Z]{1,5}[1-9][0-9]{0,8}(?::[A-Z]{1,5}[1-9][0-9]{0,8})?\z/', $query['range']))) {
            throw new ContextDenied();
        }
    }

    private static function validateEditorBody(Request $request, string $method, string $path): void
    {
        if ($method === 'GET' || self::isDocxImport($method, $path)) {
            return;
        }
        $raw = $request->getContent();
        if ($request->files->all() !== []) {
            throw new ContextDenied();
        }
        $body = [];
        if ($raw !== '') {
            if (!$request->isJson() || !str_starts_with(ltrim($raw), '{')) {
                throw new ContextDenied();
            }
            (new JcsCanonicalizer())->canonicalize($raw, zeroFloat: false);
            $body = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            if ($body !== $request->json()->all()) {
                throw new ContextDenied();
            }
        } elseif ($request->request->all() !== []) {
            throw new ContextDenied();
        }
        $allowed = match (true) {
            str_ends_with($path, '/documents') => ['name', 'parent_id', 'type', 'content'],
            str_ends_with($path, '/commands') => ['command_id', 'policy', 'expected_generation', 'commands', 'pv'],
            str_ends_with($path, '/comments') => ['body', 'anchor', 'idempotencyKey'],
            str_ends_with($path, '/resolution') => ['version', 'value'],
            str_ends_with($path, '/docx/export') => ['idempotencyKey'],
            str_ends_with($path, '/ai/sessions') => ['retention_seconds', 'title', 'client_request_id', 'provider', 'model', 'consented_recipient'],
            preg_match('#/ai/sessions/[0-9a-f-]{36}\z#D', $path) === 1 => ['title', 'provider', 'model', 'recipient', 'consented_recipient'],
            str_ends_with($path, '/rules') || preg_match('#/ai/sessions/[0-9a-f-]{36}/rules/[0-9a-f-]{36}\z#D', $path) === 1 => ['body', 'pinned'],
            str_ends_with($path, '/messages') => ['message_id', 'content', 'selection', 'document_text', 'outline'],
            str_ends_with($path, '/confirm') => ['update_sha256'],
            default => [],
        };
        if (array_diff(array_keys($body), $allowed)) {
            throw new ContextDenied();
        }
        if (str_contains($path, '/ai/')) {
            self::validateAiPayload($request, $path, $body);
        }
        if (str_ends_with($path, '/commands')) {
            $pv = $body['pv'] ?? null;
            if (!is_array($pv) || count($pv) !== 4 || array_diff(array_keys($pv), ['global', 'drive', 'node', 'subject'])
                || !array_all($pv, static fn ($value) => is_int($value) && $value >= 0 && $value <= 9_007_199_254_740_991)
                || !is_string($body['command_id'] ?? null) || $body['command_id'] === ''
                || !is_array($body['commands'] ?? null) || !array_is_list($body['commands']) || $body['commands'] === []
                || (!isset($body['expected_generation']) && !$request->headers->has('If-Match'))
                || !preg_match('/\A[A-Za-z0-9._:-]{1,200}\z/', (string) $request->header('Idempotency-Key'))) {
                throw new ContextDenied();
            }
        }
    }

    private static function validateAiPayload(Request $request, string $path, array $body): void
    {
        $identifier = static fn ($value): bool => is_string($value) && preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/', $value) === 1;
        $text = static fn ($value, int $max): bool => is_string($value)
            && !str_contains($value, "\0") && mb_strlen($value) <= $max;
        $key = $request->header('Idempotency-Key');
        $bound = match (true) {
            str_ends_with($path, '/ai/sessions') => 'client_request_id',
            str_ends_with($path, '/messages') => 'message_id',
            str_ends_with($path, '/confirm') => 'update_sha256',
            default => null,
        };
        if (!$identifier($key) || ($bound !== null && ($body[$bound] ?? null) !== $key)
            || ($bound === 'update_sha256' && !preg_match('/\A[0-9a-f]{64}\z/', $key))
            || ($bound === 'message_id' && (!$text($body['content'] ?? null, 2000) || trim($body['content']) === ''))
            || (str_ends_with($path, '/rules') && !isset($body['body']))) {
            throw new ContextDenied();
        }
        foreach ($body as $field => $value) {
            $valid = match ($field) {
                'title' => $text($value, 160),
                'body' => $text($value, 500),
                'pinned' => is_bool($value),
                'retention_seconds' => is_int($value) && $value >= 60 && $value <= 604800,
                'provider', 'model', 'recipient', 'consented_recipient' => $value === null || $identifier($value),
                'document_text' => $text($value, 12000),
                'outline' => is_array($value) && array_is_list($value) && count($value) <= 20
                    && array_all($value, static fn ($item) => $text($item, 80)),
                'selection' => $value === null || (is_array($value)
                    && !array_diff(array_keys($value), ['excerpt', 'block_id'])
                    && $text($value['excerpt'] ?? null, 8000)
                    && (!array_key_exists('block_id', $value) || $identifier($value['block_id']))),
                default => true,
            };
            if (!$valid) {
                throw new ContextDenied();
            }
        }
    }

    public static function validateNewBody(Request $request, string $method, string $path): void
    {
        if (self::editorRead($method, $path) || self::editorWrite($method, $path)) {
            self::validateEditorBody($request, $method, $path);

            return;
        }
        $driveCreate = $method === 'POST' && $path === '/api/v1/drives';
        $tusCreate = $method === 'POST' && $path === '/api/v1/files/uploads/tus';
        $mutation = self::newWrite($method, $path) || self::capability($method, $path) === FilesDrivePrincipal::PUBLISH;
        $signingJsonPost = $method === 'POST' && preg_match('#\A/(?:api/v1/templates/jobs/[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}/seal|api/v1/files/signing/safe/[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}/download-grant)\z#D', $path) === 1;
        if (in_array($path, [ResolvePointerWireHandler::PATH, RetainRevisionWireHandler::PATH, ReadSealedSigningRevisionWireHandler::PATH], true)) {
            // WireProtocol verifies the JCS body against its signed digest.
            return;
        }
        if (!$signingJsonPost && !str_ends_with($path, '/resolve-pointer') && !$tusCreate && !$driveCreate && (!$mutation || self::isRevisionUpload($method, $path))) {
            return;
        }
        if (($tusCreate || $driveCreate) && $request->query() !== []) {
            throw new ContextDenied();
        }
        $raw = $request->getContent();
        if ($raw === '') {
            if ($request->request->all() !== [] || $request->files->all() !== [] || $tusCreate || $driveCreate) {
                throw new ContextDenied();
            }

            return;
        }
        if (!$request->isJson() || $request->files->all() !== []
            || !str_starts_with(ltrim($raw), '{')) {
            throw new ContextDenied();
        }
        // Reject duplicate members before relying on decoded fields.
        (new JcsCanonicalizer())->canonicalize($raw, zeroFloat: true);
        $body = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        if ($body !== $request->json()->all() || ($tusCreate && ($body['nodeId'] ?? null) !== null)) {
            throw new ContextDenied();
        }
    }

    /** Prepare a private, unlinked read-only snapshot before an owner transaction exists. */
    private static function stageRevision(Request $request, bool $docx = false): array
    {
        $file = $request->file('file');
        $rawFile = $request->files->get('file');
        if (!$file instanceof \Illuminate\Http\UploadedFile || !$file->isValid()
            || $request->allFiles() !== ['file' => $file] || $request->files->all() !== ['file' => $rawFile] || $request->request->all() !== []
            || $request->query() !== [] || !str_starts_with((string) $request->header('Content-Type'), 'multipart/form-data;')) {
            throw new ContextDenied();
        }
        if ($docx && (!preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/', (string) $request->header('Idempotency-Key'))
            || strlen($file->getClientOriginalName()) > 255 || !str_ends_with(strtolower($file->getClientOriginalName()), '.docx')
            || !in_array($file->getClientMimeType(), ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/octet-stream'], true))) {
            throw new ContextDenied();
        }
        $source = fopen($file->getPathname(), 'rb');
        $temporary = tmpfile();
        if (!is_resource($source) || !is_resource($temporary)) {
            throw new ContextDenied();
        }
        try {
            $before = fstat($source);
            if ($before === false || $before['size'] < 0 || $before['size'] > ($docx ? 52_428_800 : 5_368_709_120)
                || stream_copy_to_stream($source, $temporary) !== $before['size'] || !fflush($temporary)) {
                throw new ContextDenied();
            }
            $snapshot = fopen(stream_get_meta_data($temporary)['uri'], 'rb');
            if (!is_resource($snapshot)) {
                throw new ContextDenied();
            }
            $hash = hash_init('sha256');
            if (hash_update_stream($hash, $snapshot) !== $before['size'] || !rewind($snapshot) || !rewind($source)) {
                throw new ContextDenied();
            }
            $descriptor = [
                'sha256' => hash_final($hash), 'size' => $before['size'],
                'original_name' => $file->getClientOriginalName(), 'client_mime' => $file->getClientMimeType(),
            ];
            $digest = hash('sha256', (new JcsCanonicalizer())->canonicalizeValue($descriptor, zeroFloat: true));

            return ['file' => $file, 'raw_file' => $rawFile, 'source' => $source, 'snapshot' => $snapshot, 'stat' => $before,
                'descriptor' => $descriptor, 'digest' => $digest];
        } finally {
            fclose($temporary);
        }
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
        $isLocalHttp = $this->app->environment('local')
            && is_string($origin)
            && preg_match('#\Ahttp://(?:crm-http|127\.0\.0\.1|localhost)(?::[0-9]{1,5})?\z#', $origin) === 1;
        if (!$isLocalHttp && (!is_string($origin) || preg_match('#\Ahttps://[a-zA-Z0-9.-]+(?::[0-9]{1,5})?\z#', $origin) !== 1
            || !is_string($ca) || !str_starts_with($ca, '/') || !is_file($ca))) {
            throw new ContextDenied();
        }

        // CurlWireTransport pins the peer, verifies the hostname and disallows proxies and redirects.
        return new CurlWireTransport(['crm' => $origin], static function (string $url) use ($ca, $isLocalHttp): CurlHandle {
            $handle = curl_init($url);
            $opts = [CURLOPT_MAXFILESIZE => 4096];
            if (!$isLocalHttp) {
                $opts[CURLOPT_CAINFO] = $ca;
            }
            if (!$handle || !curl_setopt_array($handle, $opts)) {
                throw new ContextDenied();
            }

            return $handle;
        });
    }
}
