<?php

declare(strict_types=1);

namespace App\Tenancy;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Http\ContextRequestBoundaryMiddleware;
use FlexChassis\Runtime\Tenancy\TenantBindingAdapter;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgAccessProof;
use Illuminate\Cache\CacheManager;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\PostgresConnection;
use Illuminate\Foundation\Application;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use JsonException;
use PDO;
use Pdo\Pgsql;
use RuntimeException;
use SodiumException;
use Tenant\Data\Context\ExtensionRef;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Selection;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Data\Verification\BindingVerificationInput;
use Tenant\Exceptions\Context\ContextDenied;
use Tenant\Exceptions\Context\ContextUnavailable;
use Throwable;

/**
 * Verifies Ed25519 SPA account-access assertions (`Authorization: Bearer <jwt>`) issued by Central IdP,
 * binds the verified PostgreSQL 19 tenant database, resolves the actor's active company/role/permissions,
 * and emits `OrgAccessProof` + `Selection::tenant(...)` for CRM HTTP endpoints.
 */
final readonly class SpaAssertionHttpAdmission
{
    private const string ASSERTION_TYPE = 'account-access+jwt';

    public function __construct(
        private CacheManager $cache,
        private Repository $config,
        private TenantBindingAdapter $binding,
        private JcsCanonicalizer $jcs = new JcsCanonicalizer,
    ) {}

    public static function register(Application $app): void
    {
        $app->bindIf('crm.tenancy.http_admission', static fn () => static fn (Request $request) => $request->attributes->get(Selection::class));

        $app->extend('crm.tenancy.http_admission', static fn (callable $next, Application $c): callable => static function (Request $request) use ($next, $c): mixed {
            if (! $request->isMethod('OPTIONS') && ! str_starts_with($request->getPathInfo(), '/internal/')) {
                $bearer = $request->bearerToken();
                if (is_string($bearer) && $bearer !== '') {
                    return $c->make(self::class)->admit($request, $bearer);
                }
            }

            return $next($request);
        });
    }

    public function admit(Request $request, string $token): Selection
    {
        $claims = $this->verifyAssertionJwt($request, $token);

        return $this->selectActor($request, $claims);
    }

    /** Only a signed Hub request can resume the context recorded when the room was issued. */
    public function admitRoom(Request $request, array $binding): Selection
    {
        $request->headers->set('FlexCrm-Company-Id', $binding['company']);
        $request->headers->set('FlexCrm-Active-Role', $binding['role']);
        $selection = $this->selectActor($request, $binding);
        $proof = $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE);
        abort_unless($proof->companyId() === $binding['company'] && $proof->roleId() === $binding['role']
            && $proof->sessionEpoch() === $binding['session'], 403);

        return $selection;
    }

    private function selectActor(Request $request, array $claims): Selection
    {
        $accountId = $claims['aud'];
        $actorId = $claims['sub'];

        $this->verifyRevocationEpochs($request, $accountId, $actorId, (int) $claims['rev_epoch'], (int) $claims['acc_rev_epoch']);

        $record = $this->cache->store('central')->get('tenant-route:v1:'.$accountId);
        if (! is_array($record) || ($record['state'] ?? null) !== 'active'
            || ! is_array($signed = $record['signed_route'] ?? null)
            || ! is_string($record['resource_ref'] ?? null)
            || ! is_string($record['incarnation'] ?? null)
            || ! is_string($record['route_revision'] ?? null)
            || ! is_string($record['recovery_generation'] ?? null)) {
            throw new ContextUnavailable;
        }

        $pdo = $this->openVerifiedTenantConnection($record, $signed);
        try {
            $resolved = $this->resolveActorScopeAndRole($request, $pdo, $accountId, $actorId);
        } finally {
            $pdo = null;
        }

        $proof = new OrgAccessProof(
            accountId: $accountId,
            companyId: $resolved['company_id'],
            actorId: $actorId,
            roleId: $resolved['active_role_id'],
            principalType: 'spa',
            principalId: $actorId,
            accessEpoch: $resolved['access_epoch'],
            policyEpoch: $resolved['policy_epoch'],
            orgEpoch: $resolved['org_epoch'],
            effectivePermissions: $resolved['effective_permissions'],
            tokenAbilities: [],
            sessionEpoch: $resolved['session_epoch'],
            roleRevision: $resolved['role_revision'],
            sessionKey: $resolved['session_key'],
            assignableRoleIds: $resolved['assignable_role_ids'],
        );

        $request->attributes->set(AccessProof::REQUEST_ATTRIBUTE, $proof);
        $request->attributes->set('workspace.room.context', [
            'aud' => $accountId, 'sub' => $actorId, 'company' => $proof->companyId(),
            'role' => $proof->roleId(), 'session' => $proof->sessionEpoch(),
            'rev_epoch' => $claims['rev_epoch'], 'acc_rev_epoch' => $claims['acc_rev_epoch'],
        ]);
        $request->attributes->set('flexcrm.tenant_route_meta', [
            'account_slug' => is_string($record['account_slug'] ?? null) ? $record['account_slug'] : '',
            'account_name' => is_string($record['account_name'] ?? null) ? $record['account_name'] : '',
            'subdomain_host' => is_string($record['subdomain_host'] ?? null) ? $record['subdomain_host'] : '',
            'companies' => $resolved['companies'],
            'active_role_code' => $resolved['active_role_code'],
            'active_role_name' => $resolved['active_role_name'],
        ]);

        $scope = new ExtensionRef(OrgScopeExtensionDecoder::TYPE, OrgScopeExtensionDecoder::VERSION, true, [
            'companyId' => $resolved['company_id'],
            'companyMode' => 'scoped',
            'activeRoleId' => $resolved['active_role_id'],
            'activeRoleSlug' => $resolved['active_role_code'],
            'orgEpoch' => (string) $resolved['org_epoch'],
            'actorId' => $actorId,
        ]);

        return Selection::tenant(
            new IsolationIdentity('account', $accountId),
            new ProfileRef('laravel-pg-database', 1),
            [$scope],
            new BindingExpectation($record['resource_ref'], $record['incarnation'], $record['route_revision']),
        );
    }

    /** Local composition only. Resolve the signed route again for each owning cell. */
    public function workspaceConnection(AccessProof $proof, string $cell): PostgresConnection
    {
        $role = match ($cell) {
            'messenger' => 'messenger_runtime',
            'files' => 'office_files_runtime',
            'organization' => 'crm_core_worker',
        };
        $password = getenv('DEV_WORKSPACE_DB_PASSWORD');
        if ($this->config->get('app.env') !== 'local' || ! $password) {
            throw new ContextDenied;
        }
        $record = $this->cache->store('central')->get('tenant-route:v1:'.$proof->accountId());
        if (! is_array($record) || ($record['state'] ?? null) !== 'active'
            || ($record['resource_ref'] ?? null) !== 'account:'.$proof->accountId()
            || ! is_array($record['signed_route'] ?? null)) {
            throw new ContextUnavailable;
        }

        $pdo = $this->openVerifiedTenantConnection($record, $record['signed_route'], $role, $password);

        return new PostgresConnection($pdo, $record['signed_route']['database'], config: [
            'name' => 'workspace_'.$cell, 'driver' => 'pgsql', 'username' => $role,
        ]);
    }

    /** @return array<string, mixed> */
    private function verifyAssertionJwt(Request $request, string $token): array
    {
        if (strlen($token) > 16384 || preg_match('/\A([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)\z/', $token, $parts) !== 1) {
            throw $this->unauthorized($request, 'invalid_assertion', 'Malformed access assertion.');
        }

        try {
            $header = $this->decodeJcsObject($parts[1], $request);
            if (count($header) !== 3
                || ($header['alg'] ?? null) !== 'EdDSA'
                || ($header['typ'] ?? null) !== self::ASSERTION_TYPE
                || ! is_string($kid = $header['kid'] ?? null)
                || preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/', $kid) !== 1) {
                throw $this->unauthorized($request, 'invalid_assertion', 'Unsupported assertion header.');
            }

            $sig = $this->unbase64Url($parts[3], $request);
            if (strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
                throw $this->unauthorized($request, 'invalid_assertion', 'Invalid assertion signature size.');
            }

            $publicKey = $this->loadIdpPublicKey($kid);
            if ($publicKey === null || ! sodium_crypto_sign_verify_detached($sig, $parts[1].'.'.$parts[2], $publicKey)) {
                throw $this->unauthorized($request, 'invalid_assertion', 'Assertion signature verification failed.');
            }

            $claims = $this->decodeJcsObject($parts[2], $request);
        } catch (HttpResponseException $e) {
            throw $e;
        } catch (JsonException|SodiumException|RuntimeException) {
            throw $this->unauthorized($request, 'invalid_assertion', 'Unable to verify access assertion.');
        }

        $expectedIssuer = (string) $this->config->get('auth_idp.issuer', 'https://id.flex1.ru');
        $now = time();
        if (($claims['iss'] ?? null) !== $expectedIssuer
            || ! is_string($claims['sub'] ?? null) || ! UuidV7::isValid($claims['sub'])
            || ! is_string($claims['aud'] ?? null) || ! UuidV7::isValid($claims['aud'])
            || ! is_string($claims['jti'] ?? null) || ! UuidV7::isValid($claims['jti'])
            || ! is_int($claims['iat'] ?? null) || ! is_int($claims['exp'] ?? null)
            || $claims['iat'] > $now + 5
            || $claims['exp'] <= $now
            || ! is_int($claims['rev_epoch'] ?? null) || $claims['rev_epoch'] < 1
            || ! is_int($claims['acc_rev_epoch'] ?? null) || $claims['acc_rev_epoch'] < 1) {
            throw $this->unauthorized($request, 'invalid_assertion', 'Access assertion claims are expired or invalid.');
        }

        return $claims;
    }

    private function loadIdpPublicKey(string $kid): ?string
    {
        $dir = (string) $this->config->get('auth_idp.verification_key_directory', '/run/secrets/crm/idp-ed25519');
        $raw = (new FileSecrets($dir))->read('verification.json');
        $ring = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        $encoded = $ring['keys'][$kid] ?? null;
        $key = is_string($encoded) ? base64_decode($encoded, true) : false;

        return $key !== false && strlen($key) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES ? $key : null;
    }

    private function verifyRevocationEpochs(Request $request, string $accountId, string $actorId, int $globalEpoch, int $accountEpoch): void
    {
        $store = $this->cache->store('central');
        $revGlobal = $store->get('rev:global:'.$actorId);
        $revAccount = $store->get('rev:acc:'.$accountId.':'.$actorId);

        if ((is_numeric($revGlobal) && (int) $revGlobal > $globalEpoch)
            || (is_numeric($revAccount) && (int) $revAccount > $accountEpoch)) {
            throw $this->unauthorized($request, 'identity_revoked', 'Identity session or account membership was revoked.');
        }
    }

    /**
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>  $signed
     */
    private function openVerifiedTenantConnection(array $record, array $signed, string $role = 'crm_core_runtime', ?string $password = null): PDO
    {
        $credentials = (array) $this->config->get('database.connections.tenant_http', []);
        $route = [
            'driver' => 'pgsql',
            'host' => $signed['host'] ?? null,
            'port' => $signed['port'] ?? null,
            'database' => $signed['database'] ?? null,
            'username' => $role,
            'password' => $password ?? $credentials['password'] ?? null,
            'sslmode' => $credentials['sslmode'] ?? 'verify-full',
            'options' => $credentials['options'] ?? [
                Pgsql::ATTR_DISABLE_PREPARES => true,
                PDO::ATTR_PERSISTENT => false,
                PDO::ATTR_EMULATE_PREPARES => false,
            ],
        ];

        $dsn = sprintf(
            'pgsql:host=%s;port=%d;dbname=%s;sslmode=%s;connect_timeout=5',
            (string) $route['host'],
            (int) $route['port'],
            (string) $route['database'],
            (string) $route['sslmode'],
        );
        $pdo = new PDO($dsn, $role, (string) ($route['password'] ?? ''), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_PERSISTENT => false,
            PDO::ATTR_EMULATE_PREPARES => false,
            Pgsql::ATTR_DISABLE_PREPARES => true,
        ]);

        $input = new BindingVerificationInput(
            new BindingExpectation($record['resource_ref'], $record['incarnation'], $record['route_revision']),
            $this->binding->fromRoute($route, [
                'signed_route' => $signed,
                'recovery_generation' => $record['recovery_generation'],
            ]),
        );
        $this->binding->verifyConnection($input, $pdo);

        return $pdo;
    }

    /**
     * @return array{
     *     company_id: string,
     *     companies: list<object>,
     *     active_role_id: string,
     *     active_role_code: string,
     *     active_role_name: string,
     *     session_key: string,
     *     session_epoch: int,
     *     role_revision: int,
     *     access_epoch: int,
     *     policy_epoch: int,
     *     org_epoch: int,
     *     effective_permissions: list<string>,
     *     assignable_role_ids: list<string>
     * }
     */
    private function resolveActorScopeAndRole(Request $request, PDO $pdo, string $accountId, string $actorId): array
    {
        $pdo->beginTransaction();
        try {
            $pdo->prepare(<<<'SQL'
                SELECT pg_catalog.set_config('flexcrm.account_id', ?, true),
                       pg_catalog.set_config('flexcrm.actor_id', ?, true),
                       pg_catalog.set_config('flexcrm.company_mode', 'scoped', true)
                SQL)->execute([$accountId, $actorId]);

            $userStmt = $pdo->prepare("SELECT id FROM org.org_users WHERE id = ? AND status = 'active' AND deleted_at IS NULL AND seat_state <> 'deactivated' LIMIT 1");
            $userStmt->execute([$actorId]);
            if ($userStmt->fetchColumn() !== $actorId) {
                throw new ContextDenied;
            }

            $compStmt = $pdo->prepare(<<<'SQL'
                SELECT company_id, is_default
                  FROM org.org_company_members
                 WHERE user_id = ? AND deleted_at IS NULL
                 ORDER BY is_default DESC, company_id ASC
                SQL);
            $compStmt->execute([$actorId]);
            $memberships = $compStmt->fetchAll(PDO::FETCH_ASSOC);
            if ($memberships === []) {
                throw new ContextDenied;
            }

            $candidateIds = array_values(array_map(static fn (array $r): string => (string) $r['company_id'], $memberships));
            $pdo->prepare("SELECT pg_catalog.set_config('flexcrm.visible_company_ids', ?, true)")
                ->execute(['{'.implode(',', $candidateIds).'}']);

            // Read names while all verified memberships are visible. Subsequent queries are company-scoped.
            $activeRows = $pdo->query('SELECT id AS company_id, name, is_primary FROM org.org_companies WHERE deleted_at IS NULL ORDER BY is_primary DESC, name, id')->fetchAll(PDO::FETCH_OBJ);
            $activeLookup = array_column($activeRows, null, 'company_id');
            $visibleIds = array_values(array_filter(
                $candidateIds,
                static fn (string $id): bool => isset($activeLookup[$id]),
            ));
            if ($visibleIds === []) {
                throw new ContextDenied;
            }

            $requestedCompany = $request->headers->get('FlexCrm-Company-Id') ?? $request->headers->get('X-Company-Id');
            if ($requestedCompany !== null && ! in_array($requestedCompany, $visibleIds, true)) {
                throw new ContextDenied;
            }
            $companyId = $requestedCompany ?? $visibleIds[0];

            $pdo->prepare("SELECT pg_catalog.set_config('flexcrm.company_id', ?, true), pg_catalog.set_config('flexcrm.visible_company_ids', ?, true)")
                ->execute([$companyId, '{'.implode(',', $visibleIds).'}']);

            $rolesStmt = $pdo->prepare(<<<'SQL'
                SELECT a.id AS assignment_id, a.is_default, r.id AS role_id, r.code, r.name, r.role_revision
                  FROM access.acc_user_role_assignments a
                  JOIN access.acc_roles r ON r.id = a.role_id
                 WHERE a.company_id = ? AND a.principal_type = 'user' AND a.principal_id = ?
                   AND a.revoked_at IS NULL AND (a.expires_at IS NULL OR a.expires_at > pg_catalog.clock_timestamp())
                   AND r.azguard_panel = 'crm' AND r.deleted_at IS NULL AND r.is_archived = false
                   AND (r.company_id IS NULL OR r.company_id = ?)
                 ORDER BY a.is_default DESC, a.id ASC
                SQL);
            $rolesStmt->execute([$companyId, $actorId, $companyId]);
            $assignments = $rolesStmt->fetchAll(PDO::FETCH_ASSOC);
            if ($assignments === []) {
                throw new ContextDenied;
            }

            $assignableIds = array_values(array_unique(array_map(static fn (array $r): string => (string) $r['role_id'], $assignments)));
            // Preserve the established primary-company session and isolate other companies' roles.
            $suffix = $activeLookup[$companyId]->is_primary ? '' : ':'.$companyId;
            $sessionKey = hash('sha256', "spa:{$accountId}:{$actorId}".$suffix);

            $sessStmt = $pdo->prepare(<<<'SQL'
                SELECT s.active_role_id, s.assignment_id, s.session_epoch, s.bound_role_revision, r.code, r.name
                  FROM access.acc_active_role_sessions s
                  JOIN access.acc_roles r ON r.id = s.active_role_id
                 WHERE s.session_key = ? AND s.channel = 'web_session' AND s.company_id = ?
                   AND s.principal_type = 'user' AND s.principal_id = ?
                   AND s.invalidated_at IS NULL AND (s.expires_at IS NULL OR s.expires_at > pg_catalog.clock_timestamp())
                 ORDER BY s.updated_at DESC
                 LIMIT 1
                SQL);
            $sessStmt->execute([$sessionKey, $companyId, $actorId]);
            $activeSession = $sessStmt->fetch(PDO::FETCH_ASSOC);

            if (is_array($activeSession) && array_any($assignments, static fn (array $assignment): bool =>
                $assignment['assignment_id'] === $activeSession['assignment_id']
                && $assignment['role_id'] === $activeSession['active_role_id'])) {
                $activeRoleId = (string) $activeSession['active_role_id'];
                $activeRoleCode = (string) $activeSession['code'];
                $activeRoleName = (string) $activeSession['name'];
                $sessionEpoch = (int) $activeSession['session_epoch'];
                $roleRevision = (int) $activeSession['bound_role_revision'];
            } else {
                $default = $assignments[0];
                $activeRoleId = (string) $default['role_id'];
                $activeRoleCode = (string) $default['code'];
                $activeRoleName = (string) $default['name'];
                $roleRevision = (int) $default['role_revision'];

                $open = $pdo->prepare(<<<'SQL'
                    INSERT INTO access.acc_active_role_sessions AS existing (
                        id, account_id, session_key, channel, principal_type, principal_id, company_id,
                        active_role_id, assignment_id, bound_role_revision, session_epoch, switched_at, last_seen_at
                    ) VALUES (?, ?, ?, 'web_session', 'user', ?, ?, ?, ?, ?, 1, pg_catalog.clock_timestamp(), pg_catalog.clock_timestamp())
                    ON CONFLICT (session_key, channel) DO UPDATE SET
                        account_id = EXCLUDED.account_id,
                        company_id = EXCLUDED.company_id,
                        active_role_id = EXCLUDED.active_role_id,
                        assignment_id = EXCLUDED.assignment_id,
                        bound_role_revision = EXCLUDED.bound_role_revision,
                        session_epoch = existing.session_epoch + 1,
                        expires_at = NULL,
                        switched_at = pg_catalog.clock_timestamp(),
                        invalidated_at = NULL,
                        invalidation_reason = NULL,
                        last_seen_at = pg_catalog.clock_timestamp()
                    WHERE existing.account_id = EXCLUDED.account_id AND existing.company_id = EXCLUDED.company_id
                        AND existing.principal_id = EXCLUDED.principal_id AND existing.principal_type = 'user'
                        AND ((existing.invalidated_at IS NOT NULL AND existing.assignment_id <> EXCLUDED.assignment_id)
                            OR (existing.invalidated_at IS NULL
                                AND (existing.expires_at IS NULL OR existing.expires_at > pg_catalog.clock_timestamp())
                                AND existing.assignment_id = ? AND existing.session_epoch = ?))
                    RETURNING session_epoch
                    SQL);
                $open->execute([
                    UuidV7::generate(), $accountId, $sessionKey, $actorId, $companyId,
                    $activeRoleId, $default['assignment_id'], $roleRevision,
                    $activeSession['assignment_id'] ?? null, $activeSession['session_epoch'] ?? null,
                ]);
                $sessionEpoch = (int) $open->fetchColumn();
                if ($sessionEpoch < 1) {
                    // A role switch cannot renew an expired session or overwrite a concurrent switch.
                    throw new HttpResponseException(ContextRequestBoundaryMiddleware::problem(
                        $request, 'urn:flexcrm:error:', 'access.role_inactive', 'Inactive role', 403,
                        'The selected role is no longer active.', false,
                    ));
                }
            }

            $permStmt = $pdo->prepare("SELECT permission_key FROM access.acc_role_permissions WHERE role_id = ?
                GROUP BY permission_key HAVING bool_and(effect = 'allow') ORDER BY permission_key");
            $permStmt->execute([$activeRoleId]);
            $permissions = array_values(array_map('strval', $permStmt->fetchAll(PDO::FETCH_COLUMN)));

            $fenceStmt = $pdo->prepare("SELECT access_epoch, org_scope_epoch FROM access.acc_epoch_fence WHERE principal_type = 'user' AND principal_id = ? AND company_id = ?");
            $fenceStmt->execute([$actorId, $companyId]);
            $fence = $fenceStmt->fetch(PDO::FETCH_ASSOC) ?: ['access_epoch' => 1, 'org_scope_epoch' => 1];

            $policyEpoch = (int) ($pdo->query('SELECT policy_epoch FROM org.org_entitlement_cache WHERE id = 1')->fetchColumn() ?: 1);
            $treeEpoch = (int) ($pdo->query('SELECT hierarchy_epoch FROM org.org_tree_meta WHERE id = 1')->fetchColumn() ?: 1);

            $pdo->commit();

            return [
                'company_id' => $companyId,
                'companies' => array_values(array_intersect_key($activeLookup, array_flip($visibleIds))),
                'active_role_id' => $activeRoleId,
                'active_role_code' => $activeRoleCode,
                'active_role_name' => $activeRoleName,
                'session_key' => $sessionKey,
                'session_epoch' => $sessionEpoch,
                'role_revision' => $roleRevision,
                'access_epoch' => max(1, (int) $fence['access_epoch']),
                'policy_epoch' => max(1, $policyEpoch),
                'org_epoch' => max(1, (int) $fence['org_scope_epoch'], $treeEpoch),
                'effective_permissions' => $permissions,
                'assignable_role_ids' => $assignableIds,
            ];
        } catch (Throwable $failure) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($failure instanceof ContextDenied || $failure instanceof HttpResponseException) {
                throw $failure;
            }
            throw new ContextDenied;
        }
    }

    /** @return array<string, mixed> */
    private function decodeJcsObject(string $encoded, Request $request): array
    {
        $json = $this->unbase64Url($encoded, $request);
        $canonical = $this->jcs->canonicalize($json, zeroFloat: true);
        if (! str_starts_with($canonical, '{') || $canonical !== $json) {
            throw $this->unauthorized($request, 'invalid_assertion', 'Non-canonical assertion segment.');
        }

        return json_decode($canonical, true, flags: JSON_THROW_ON_ERROR);
    }

    private function unbase64Url(string $encoded, Request $request): string
    {
        $decoded = sodium_base642bin($encoded, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        if (sodium_bin2base64($decoded, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING) !== $encoded) {
            throw $this->unauthorized($request, 'invalid_assertion', 'Invalid base64url segment.');
        }

        return $decoded;
    }

    private function unauthorized(Request $request, string $code, string $detail): HttpResponseException
    {
        $trace = $request->headers->get('traceparent');
        $traceId = is_string($trace) && preg_match('/\A00-([a-f0-9]{32})-[a-f0-9]{16}-[a-f0-9]{2}\z/', $trace, $m) === 1
            ? $m[1]
            : bin2hex(random_bytes(16));

        return new HttpResponseException(new JsonResponse([
            'type' => 'urn:flexcrm:error:'.$code,
            'title' => 'Authentication failed',
            'status' => 401,
            'detail' => $detail,
            'error_code' => $code,
            'retryable' => false,
            'trace_id' => $traceId,
        ], 401, [
            'Content-Type' => 'application/problem+json',
            'Cache-Control' => 'no-store',
        ]));
    }
}
