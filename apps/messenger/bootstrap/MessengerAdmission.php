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
use FlexCrm\Modules\Messenger\Application\Ports\{AttachmentRepository, ChatGateway, ContentAddressedStorage, MalwareScanner, MessengerTransaction, UploadSessions, VaulterMediaAuthority, VoiceWaveforms};
use FlexCrm\Modules\Messenger\Application\Services\{ChannelPolicy, MessengerAttachments};
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\Infrastructure\Wire\{ResolveFilesPointerClient, RetainRevisionClient};
use FlexCrm\Modules\Notifications\Domain\{RealtimePrincipal, RealtimeUserKey};
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Exceptions\Context\ContextDenied;
use Throwable;
use WeakReference;

final readonly class MessengerAdmission
{
    private const string ENDPOINT = '/internal/v1/access/messenger-admission';
    private const string ATTACH = 'messenger.message.attach';
    private const string READ = 'messenger.channel.read';
    private const string SEND = 'messenger.message.post_internal';
    private const string REACT = 'messenger.message.react';
    private const string SEARCH = 'messenger.channel.search';
    private const string EDIT = 'messenger.message.edit';
    private const string DELETE = 'messenger.message.delete';
    private const string MEMBERSHIP = 'messenger.channel.membership';
    private const string CREATE = 'messenger.channel.create';
    private const array RESOLVE_GRANTS = [self::SEND, self::REACT, self::SEARCH, self::EDIT, self::DELETE, self::MEMBERSHIP];
    private const string INBOX_VIEW = 'notifications.inbox.view';
    private const string INBOX_MANAGE = 'notifications.inbox.manage';
    private const string PREFERENCES_MANAGE = 'notifications.preferences.manage';

    public function __construct(private Application $app, private JcsCanonicalizer $jcs) {}

    public function handle(Request $request, Closure $next): Response
    {
        $path = $request->getPathInfo();
        $permission = self::permission($request->getRealMethod(), $path);
        if ($permission === null || !$request->headers->has('Authorization')) {
            return $next($request);
        }

        try {
            if ($this->app->bound(MessengerAdmissionProof::class) || $request->attributes->has(MessengerAccess::class)
                || $request->attributes->has(RealtimePrincipal::class)) {
                throw new ContextDenied();
            }
            [$proof, $realtime] = $this->admit($request, $permission);
        } catch (Throwable) {
            return ContextRequestBoundaryMiddleware::renderTenancyFailure(new ContextDenied(), $request, 'urn:flexcrm:error:');
        }

        try {
            $this->app->bind(MessengerAttachments::class, static fn (Application $app): MessengerAttachments => new MessengerAttachments(
                $app->make(MessengerTransaction::class),
                $app->make(ChannelPolicy::class),
                $app->make(AttachmentRepository::class),
                $app->make(UploadSessions::class),
                $app->make(ContentAddressedStorage::class),
                $app->make(MalwareScanner::class),
                $app->make(VaulterMediaAuthority::class),
                $app->make(VoiceWaveforms::class),
                $app->make(ResolveFilesPointerClient::class),
                $app->make(RetainRevisionClient::class),
                $app->make(ChatGateway::class),
            ));
            $this->app->instance(MessengerAdmissionProof::class, $proof);
            $request->attributes->set(MessengerAccess::class, $proof->access);
            if ($realtime !== null) {
                $request->attributes->set(RealtimePrincipal::class, $realtime);
            }

            return $next($request);
        } finally {
            $request->attributes->remove(MessengerAccess::class);
            $request->attributes->remove(RealtimePrincipal::class);
            $this->app->forgetInstance(MessengerAdmissionProof::class);
        }
    }

    /** @return array{MessengerAdmissionProof, ?RealtimePrincipal} */
    private function admit(Request $request, string $permission): array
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
        $path = $request->getPathInfo();
        $method = $request->getRealMethod();
        $body = $request->getContent();
        $reverb = str_starts_with($path, '/broadcasting/');
        if ($tenant === null || $tenant->resourceRef !== 'account:'.$tenant->accountId
            || $request->method() !== $method || $request->headers->has('X-HTTP-Method-Override')
            || ($method === 'GET' && $body !== '') || strlen($body) > 24_000
            || ($method !== 'GET' && ($request->headers->all('Content-Type') !== ['application/json'] || !$request->isJson()))
            || explode('?', $request->getRequestUri(), 2)[0] !== $request->getPathInfo()
            || count($request->headers->all('If-Match')) > 1 || count($request->headers->all('Idempotency-Key')) > 1
            || count($request->headers->all('Authorization')) !== 1
            || count($request->headers->all('FlexCrm-Company-Id')) !== 1
            || count($request->headers->all('FlexCrm-Active-Role')) !== 1
            || !UuidV7::isValid($company) || !UuidV7::isValid($role)
            || preg_match('/\ABearer ([a-zA-Z0-9._-]{1,16384})\z/', (string) $request->header('Authorization'), $auth) !== 1) {
            throw new ContextDenied();
        }

        if ($permission === self::INBOX_MANAGE && ($body !== '{}' || str_contains($request->getRequestUri(), '?'))) {
            throw new ContextDenied();
        }
        if ($reverb) {
            $this->assertRealtimeCommand($request, $tenant->accountId);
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
        $resolve = self::isResolve($path);
        $attach = $permission === self::SEND && str_ends_with($path, '/attachments');
        if (!is_array($proof) || count($proof) !== (($resolve || $attach) ? 10 : 9) || ($proof['issuer'] ?? null) !== 'crm'
            || ($proof['audience'] ?? null) !== 'messenger' || ($proof['permission'] ?? null) !== $permission
            || !preg_match('/\A[a-z][a-z0-9_]{1,63}\z/', $proof['active_role_slug'] ?? '')
            || ($proof['nonce'] ?? null) !== $nonce || ($proof['challenge_sha256'] ?? null) !== hash('sha256', $body)
            || !is_int($proof['expires_ms'] ?? null) || $proof['expires_ms'] > $issued + 3000
            || $proof['expires_ms'] <= microtime(true) * 1000 || !UuidV7::isValid($proof['actor_id'] ?? '')) {
            throw new ContextDenied();
        }
        $additional = ($resolve || $attach) ? ($proof['additional_permissions'] ?? null) : [];
        if (($attach ? $additional !== [self::ATTACH] : !self::validAdditionalPermissions($additional))
            || !is_array($proof['versions'] ?? null)) {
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

        $versions = $proof['versions'];
        $wireClaims = [
            'account_id' => $scope->accountId, 'incarnation' => $scope->incarnation, 'company_id' => $scope->scopeId,
            'company_mode' => $scope->scopeMode->value, 'actor_id' => $scope->actorId,
            'active_role_id' => $scope->activeRoleId, 'active_role_slug' => $scope->activeRoleSlug,
            'role_revision' => $versions['role_revision'] ?? null, 'policy_epoch' => $versions['policy_epoch'] ?? null,
            'access_epoch' => $versions['access_epoch'] ?? null, 'org_epoch' => max($versions['org_scope_epoch'] ?? 0, $versions['hierarchy_epoch'] ?? 0),
            'issuer_cell' => 'messenger', 'audience_cell' => 'crm', 'issued_at_unix_ms' => (int) (microtime(true) * 1000),
            'nonce' => bin2hex(random_bytes(16)), 'hop_count' => 0,
        ];
        $capabilities = in_array($permission, [self::INBOX_VIEW, self::INBOX_MANAGE, self::PREFERENCES_MANAGE], true)
            ? [$permission]
            : array_values(array_unique(['comms.messenger.enabled', self::READ, $permission, ...$additional]));
        if ($permission === self::CREATE) {
            $capabilities[] = 'comms.channel.create';
        }
        $access = new MessengerAccess($scope, false, $capabilities, $wireClaims);
        $admitted = new MessengerAdmissionProof($access, $permission, $versions, $this->app->make(TenantSqlGuard::class),
            WeakReference::create($request), $fingerprint, hash('sha256', $auth[0]), $proof['expires_ms'], $budget);
        $realtime = null;
        if ($reverb) {
            $session = hash('sha256', implode(':', [
                $scope->accountId, $scope->scopeId, $scope->actorId, $scope->activeRoleId, $versions['session_id'],
                $versions['assignment_id'], $versions['session_epoch'], $versions['role_revision'], $versions['access_epoch'],
            ]));
            $realtime = new RealtimePrincipal($scope, $session);
        }

        return [$admitted, $realtime];
    }

    private function assertRealtimeCommand(Request $request, string $account): void
    {
        if (str_contains($request->getRequestUri(), '?') || $request->query->count() !== 0 || strlen($request->getContent()) > 1024) {
            throw new ContextDenied();
        }
        $canonical = $this->jcs->canonicalize($request->getContent(), zeroFloat: true);
        $data = json_decode($canonical, true, flags: JSON_THROW_ON_ERROR);
        $expected = $request->getPathInfo() === '/broadcasting/user-auth' ? ['socket_id'] : ['channel_name', 'socket_id'];
        $parsed = $request->input();
        ksort($parsed, SORT_STRING);
        if (!is_array($data) || array_keys($data) !== $expected || !RealtimeUserKey::validSocket($data['socket_id'] ?? null)
            || $data !== $parsed) {
            throw new ContextDenied();
        }
        if (count($expected) === 2) {
            $name = $data['channel_name'] ?? null;
            $prefix = preg_quote('private-chatom.tenant.'.str_replace('-', '', $account).'.', '#');
            if (!is_string($name) || !preg_match('#\A'.$prefix.'(?:msg|ent)\.[0-9a-f-]{36}\.v[1-9][0-9]{0,18}\z#D', $name)) {
                throw new ContextDenied();
            }
        }
    }


    /** Returns the sole permission required by this exact browser operation. */
    private static function permission(string $method, string $path): ?string
    {
        $uuid = '[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}';
        $comms = '/api/v1/comms';
        $discussion = '/api/v1/(?:comms/)?discussions';
        $subject = $discussion.'/(?:task|deal|tenant_company)/'.$uuid;
        $channel = $comms.'/channels/'.$uuid;

        $attachment = '/api/v1/discussions/(?:task|deal|tenant_company)/'.$uuid.'/messages/'.$uuid.'/attachments';
        if ($method === 'POST' && preg_match('#\A(?:'.$channel.'/attachments|'.$attachment.')\z#D', $path)) {
            return self::SEND;
        }
        if ($method === 'GET' && preg_match('#\A'.$attachment.'/'.$uuid.'\z#D', $path)) {
            return self::READ;
        }

        $inbox = '/api/v1/notifications';
        if ($method === 'GET' && ($path === $inbox || preg_match('#\A'.$inbox.'/'.$uuid.'/open\z#D', $path))) {
            return self::INBOX_VIEW;
        }
        if ($method === 'POST' && ($path === $inbox.'/read-all' || preg_match('#\A'.$inbox.'/'.$uuid.'/read\z#D', $path))) {
            return self::INBOX_MANAGE;
        }
        $preferences = $inbox.'/preferences';
        if (($method === 'GET' && ($path === $preferences || preg_match('#\A'.$preferences.'/tests/'.$uuid.'\z#D', $path)))
            || ($method === 'PUT' && $path === $preferences)
            || ($method === 'POST' && in_array($path, [$preferences.'/preview', $preferences.'/test'], true))) {
            return self::PREFERENCES_MANAGE;
        }

        if ($method === 'POST' && in_array($path, [
            '/api/v1/discussions/resolve', '/api/v1/comms/discussions/resolve', '/broadcasting/user-auth', '/broadcasting/auth',
        ], true)) {
            return self::READ;
        }
        if ($method === 'POST' && in_array($path, [$comms.'/channels', $comms.'/direct'], true)) {
            return self::CREATE;
        }
        if ($method === 'GET' && preg_match('#\A(?:'.$channel.'|'.$subject.')/messages/'.$uuid.'/task-links\z#D', $path)) {
            return self::READ;
        }
        if ($method === 'GET' && preg_match('#\A(?:'.$channel.'|'.$subject.')/messages/search\z#D', $path)) {
            return self::SEARCH;
        }
        if ($method === 'GET' && preg_match('#\A'.$channel.'/members\z#D', $path)) {
            return self::READ;
        }
        if ($method === 'PUT' && preg_match('#\A'.$channel.'/members/'.$uuid.'\z#D', $path)) {
            return self::MEMBERSHIP;
        }
        if (in_array($method, ['PATCH', 'DELETE'], true) && preg_match('#\A(?:'.$channel.'|'.$subject.')/messages/'.$uuid.'\z#D', $path)) {
            return $method === 'PATCH' ? self::EDIT : self::DELETE;
        }
        if ($method === 'PUT' && preg_match('#\A(?:'.$channel.'|'.$subject.')/messages/'.$uuid.'/reactions\z#D', $path)) {
            return self::REACT;
        }
        if ($method === 'GET' && ($path === $comms.'/channels'
            || preg_match('#\A(?:'.$channel.'|'.$subject.')/messages(?:/by-client-id)?\z#D', $path)
            || preg_match('#\A(?:'.$discussion.'/resolve-status/'.$uuid.'|'.$comms.'/attachments/'.$uuid.')\z#D', $path))) {
            return self::READ;
        }
        if ($method === 'PUT' && preg_match('#\A(?:'.$channel.'|'.$subject.')/watermark\z#D', $path)) {
            return self::READ;
        }
        if ($method === 'POST' && preg_match('#\A(?:'.$channel.'|'.$subject.')/(?:messages|typing/(?:start|stop))\z#D', $path)) {
            return self::SEND;
        }
        if ($method === 'POST' && preg_match('#\A'.$comms.'/messages/'.$uuid.'/reactions\z#D', $path)) {
            return self::REACT;
        }

        return null;
    }

    private static function validAdditionalPermissions(mixed $additional): bool
    {
        return is_array($additional) && array_is_list($additional) && count($additional) <= count(self::RESOLVE_GRANTS)
            && array_filter($additional, static fn ($value): bool => in_array($value, self::RESOLVE_GRANTS, true)) === $additional
            && count(array_unique($additional)) === count($additional);
    }

    private static function isResolve(string $path): bool
    {
        return in_array($path, ['/api/v1/discussions/resolve', '/api/v1/comms/discussions/resolve'], true);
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
