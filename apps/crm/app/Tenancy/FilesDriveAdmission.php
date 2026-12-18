<?php

declare(strict_types=1);

namespace App\Tenancy;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Signing\WireSignatureVerifier;
use FlexChassis\Wire\Signing\WireSigner;
use FlexCrm\Modules\Access\Application\Services\SignedTariffGate;
use FlexCrm\Modules\Access\Application\Workspace\WorkspaceAccess;
use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\Organization\Contracts\SignedSnapshotVerifier;
use FlexCrm\Modules\Organization\Infrastructure\Identity\MountedProfileWireKeys;
use Illuminate\Cache\CacheManager;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Data\Context\Selection;
use Tenant\Exceptions\Context\ContextDenied;
use Throwable;

final readonly class FilesDriveAdmission
{
    public const string PATH = '/internal/v1/access/files-drive-admission';
    private const string PERMISSION = 'files.objects.read';
    private const array FIELDS = ['id', 'name', 'profile', 'status'];
    private const array NODE_FIELDS = [
        'id', 'drive_id', 'parent_id', 'kind', 'name', 'mime', 'extension', 'size_bytes', 'sequence', 'etag',
        'inherits_access', 'properties', 'created_at', 'created_by', 'updated_at', 'updated_by',
        'content_modified_at', 'content_modified_by', 'trashed_at', 'trashed_by', 'trash_root',
        'presentation', 'presentation.handler', 'presentation.document_type', 'presentation.type_available',
        'presentation.viewer', 'presentation.viewer.key', 'presentation.viewer.props', 'presentation.capabilities',
        'abilities', 'viewer', 'viewer.starred', 'openedAt', 'scan_status', 'file', 'file.revision_id', 'file.revision_number',
        'file.size_bytes', 'file.sha256', 'file.mime', 'file.scan_status', 'document', 'document.type',
        'document.schema_version', 'document.state_version', 'document.collab_epoch', 'document.revision_id', 'sync_key',
    ];

    private MountedProfileWireKeys $keys;

    public function __construct(private Application $app, private JcsCanonicalizer $jcs)
    {
        $this->keys = new MountedProfileWireKeys(new FileSecrets(
            $app['config']->string('org_structure.wire_key_directory', '/run/secrets/crm/wire'),
        ));
    }

    /** Called by the tenant boundary before the internal controller can run. */
    public function admit(Request $request): Selection
    {
        try {
            $body = $request->getContent();
            if ($request->getRealMethod() !== 'POST' || $request->method() !== 'POST'
                || $request->getRequestUri() !== self::PATH || !$request->isSecure()
                || strlen($body) > 4096 || $this->jcs->canonicalize($body, zeroFloat: true) !== $body
                || count($request->headers->all('Authorization')) !== 1
                || count($request->headers->all('FlexCrm-Admission-Sig')) !== 1
                || preg_match('/\ABearer ([a-zA-Z0-9._-]{1,16384})\z/', (string) $request->header('Authorization'), $auth) !== 1) {
                throw new ContextDenied();
            }
            (new WireSignatureVerifier($this->keys))->verify('files', $request->header('FlexCrm-Admission-Sig'),
                "flexcrm:files-drive:challenge:v1\n".$body);
            $challenge = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
            $now = (int) (microtime(true) * 1000);
            $method = $challenge['method'] ?? null;
            $path = $challenge['path'] ?? null;
            $capability = is_string($method) && is_string($path) ? self::capability($method, $path) : null;
            if (!is_array($challenge) || $capability === null || count($challenge) !== ($method === 'GET' ? 16 : 18)
                || ($challenge['issuer'] ?? null) !== 'files' || ($challenge['audience'] ?? null) !== 'crm'
                || !is_int($challenge['issued_ms'] ?? null) || $challenge['issued_ms'] > $now
                || ($challenge['expires_ms'] ?? null) !== $challenge['issued_ms'] + 3000
                || !hash_equals(hash('sha256', $auth[1]), $challenge['credential_sha256'] ?? '')
                || !UuidV7::isValid($challenge['account_id'] ?? '') || !UuidV7::isValid($challenge['company_id'] ?? '')
                || !UuidV7::isValid($challenge['role_id'] ?? '')
                || ($challenge['resource_ref'] ?? null) !== 'account:'.$challenge['account_id']
                || !is_string($challenge['incarnation'] ?? null) || !is_string($challenge['recovery_generation'] ?? null)
                || !preg_match('/\A[0-9a-f]{64}\z/', $challenge['nonce'] ?? '')
                || !preg_match('/\A[0-9a-f]{64}\z/', $challenge['query_sha256'] ?? '')
                || ($method !== 'GET' && !preg_match('/\A[0-9a-f]{64}\z/', $challenge['content_sha256'] ?? ''))
                || ($method !== 'GET' && !preg_match('/\A[0-9a-f]{64}\z/', $challenge['headers_sha256'] ?? ''))
                || ($challenge['request_sha256'] ?? null) !== hash('sha256', $method."\n".$path."\n".$challenge['query_sha256']
                    .($method === 'GET' ? '' : "\n".$challenge['content_sha256'])
                    .($method !== 'GET' ? "\n".$challenge['headers_sha256'] : ''))) {
                throw new ContextDenied();
            }
            $remaining = $challenge['expires_ms'] - $now;
            WireDeadlineBudget::admitInbound($remaining);
            $budget = WireDeadlineBudget::start($remaining);
            $store = $this->app->make(CacheManager::class)->store('central');
            if (!$store->add('files-drive:nonce:v1:'.$challenge['nonce'], true, 65)) {
                throw new ContextDenied();
            }

            // PAT and impersonation assertions have additional restrictions. This path accepts only SPA claims.
            $payload = sodium_base642bin(explode('.', $auth[1])[1] ?? '', SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
            $claims = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
            if (!is_array($claims) || array_diff(array_keys($claims), [
                'iss', 'sub', 'aud', 'jti', 'iat', 'exp', 'rev_epoch', 'acc_rev_epoch', 'pol_epoch',
            ]) || ($claims['aud'] ?? null) !== $challenge['account_id']) {
                throw new ContextDenied();
            }
            $request->headers->set('FlexCrm-Company-Id', $challenge['company_id']);
            $request->headers->set('FlexCrm-Active-Role', $challenge['role_id']);
            $selection = $this->app->make(SpaAssertionHttpAdmission::class)->admit($request, $auth[1]);
            $actor = $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE);
            if (!$actor instanceof AccessProof || $actor->principalType() !== 'spa'
                || !is_int($claims['pol_epoch'] ?? null) || $claims['pol_epoch'] < 1
                || $claims['pol_epoch'] !== $actor->policyEpoch()
                || $actor->accountId() !== $challenge['account_id'] || $actor->companyId() !== $challenge['company_id']
                || $actor->roleId() !== $challenge['role_id'] || $actor->sessionKey() === null
                || $selection->expectedBinding?->resourceRef !== $challenge['resource_ref']
                || $selection->expectedBinding->incarnation !== $challenge['incarnation']) {
                throw new ContextDenied();
            }

            // Bound the proof by the original assertion's expiry, even across a second boundary.
            $expires = min($challenge['expires_ms'], $claims['exp'] * 1000);
            $request->attributes->set(self::class, [$challenge, hash('sha256', $body), $expires, $budget]);

            return $selection;
        } catch (Throwable) {
            throw new ContextDenied();
        }
    }

    public function __invoke(Request $request, FlexCrmTenantSqlTransaction $transaction, SignedSnapshotVerifier $verifier): Response
    {
        try {
            [$challenge, $digest, $expires, $budget] = $request->attributes->get(self::class);
            $actor = $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE);
            $frame = $this->app->make(OrgScopeFacility::ACTIVE);
            if ($frame->recoveryGeneration !== $challenge['recovery_generation'] || !$budget->remainingMs()) {
                throw new ContextDenied();
            }
            // Read only from this frame. Mounted verification and signing keys are used after commit.
            [$versions, $snapshot, $canCreate] = $transaction->run(fn (Connection $db) => $this->readAuthority($db, $actor, $budget, self::capability($challenge['method'], $challenge['path']), $challenge['method'], $challenge['path']));
            $policy = $verifier->verify($actor->accountId(), $snapshot->payload_jcs, $snapshot->ed25519_sig, $snapshot->key_id);
            $slot = $policy->slots->{'base:plan'};
            $now = time();
            if ($policy->policy_epoch !== $actor->policyEpoch() || strtotime($policy->issued_at) > $now
                || !in_array($policy->account_billing_state, ['active', 'trial', 'grace_over_quota'], true)
                || !in_array($slot->state, ['active', 'grace'], true)
                || (isset($slot->effective_from) && strtotime($slot->effective_from) > $now)) {
                throw new ContextDenied();
            }
            $expires = min($expires, strtotime($policy->expires_at) * 1000);
            if (isset($slot->effective_until)) {
                $expires = min($expires, strtotime($slot->effective_until) * 1000);
            }
            if ($expires <= microtime(true) * 1000 || !$budget->remainingMs()) {
                throw new ContextDenied();
            }

            $proof = [
                'issuer' => 'crm', 'audience' => 'files', 'capability' => self::capability($challenge['method'], $challenge['path']),
                'nonce' => $challenge['nonce'], 'challenge_sha256' => $digest, 'expires_ms' => $expires,
                'actor_id' => $actor->actorId(), 'versions' => $versions,
            ];
            if (self::isCreatePreview($challenge['method'], $challenge['path'])) {
                $proof['can_create'] = $canCreate;
            }
            if (self::isUpload($challenge['method'], $challenge['path'])) {
                // SignedTariffGate performs cache I/O and checks the signed custody and pool epoch.
                // The authority transaction above has finished before this call.
                $seat = $this->app->make(SignedTariffGate::class)->requireAppSeat(
                    $actor->accountId(), $actor->actorId(), 'plan:base', SignedTariffGate::INTENT_MUTATE,
                );
                if (($seat['allowed'] ?? null) !== true || ($seat['is_read_only_degraded'] ?? null) !== false
                    || ($seat['seat_status'] ?? null) !== 'active' || ($seat['slot_key'] ?? null) !== 'plan:base'
                    || !is_int($seat['pool_epoch'] ?? null) || $seat['pool_epoch'] < 1
                    || ($seat['policy_epoch'] ?? null) !== $actor->policyEpoch() || !$budget->remainingMs()
                    || $expires <= microtime(true) * 1000) {
                    throw new ContextDenied();
                }
                $proof['seat'] = ['slot' => 'plan:base', 'active' => true, 'pool_epoch' => $seat['pool_epoch'],
                    'policy_epoch' => $seat['policy_epoch']];
            }
            $body = $this->jcs->canonicalizeValue($proof, zeroFloat: true);

            return new Response($body, 200, [
                'Content-Type' => 'application/json', 'Cache-Control' => 'no-store',
                'FlexCrm-Admission-Sig' => (new WireSigner($this->keys))->sign('crm', "flexcrm:files-drive:proof:v1\n".$body),
            ]);
        } catch (Throwable) {
            return new Response('', 403, ['Cache-Control' => 'no-store']);
        } finally {
            $request->attributes->remove(self::class);
        }
    }

    private static function capability(string $method, string $path): ?string
    {
        $uuid = '[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}';
        if ($method === 'GET' && (in_array($path, ['/api/v1/drives', '/api/v1/files/drive-page', '/api/v1/files/recent'], true)
            || preg_match("#\\A/api/vaulter/v1/(?:drives/$uuid/(?:nodes|search|starred)|nodes/$uuid|files/$uuid/download)\\z#D", $path))) {
            return 'office_files.company_drive.read';
        }
        if (($method === 'POST' && preg_match("#\\A/api/v1/files/nodes/$uuid/record-view\\z#D", $path))
            || (in_array($method, ['PUT', 'DELETE'], true) && preg_match("#\\A/api/vaulter/v1/nodes/$uuid/star\\z#D", $path))) {
            return 'office_files.company_drive.personal_state';
        }
        if (self::isUpload($method, $path) || ($method === 'POST' && preg_match("#\\A/api/vaulter/v1/drives/$uuid/folders\\z#D", $path))
            || ($method === 'PATCH' && preg_match("#\\A/api/vaulter/v1/nodes/$uuid\\z#D", $path))) {
            return 'office_files.company_drive.write';
        }

        return null;
    }

    private static function isCreatePreview(string $method, string $path): bool
    {
        return $method === 'GET' && preg_match('#\A/api/vaulter/v1/nodes/[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z#D', $path) === 1;
    }

    private static function isUpload(string $method, string $path): bool
    {
        return ($method === 'POST' && in_array($path, ['/api/v1/files/uploads/tus', '/api/v1/files/uploads/complete'], true))
            || (in_array($method, ['HEAD', 'PATCH'], true) && preg_match('#\A/api/v1/files/uploads/tus/[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z#D', $path) === 1);
    }

    private function readAuthority(Connection $db, AccessProof $actor, WireDeadlineBudget $budget, string $capability, string $method, string $path): array
    {
        $db->scalar("SELECT pg_catalog.set_config('statement_timeout', ?, true)", [(string) $budget->statementTimeoutMs()], false);
        if (!(new WorkspaceAccess($db, $actor))->companyScope(self::PERMISSION)) {
            throw new ContextDenied();
        }
        if ($capability === 'office_files.company_drive.write') {
            $fields = $method === 'PATCH' && !self::isUpload($method, $path) ? ['name'] : ['name', 'parent_id'];
            if (!$this->canWriteFields($db, $actor, $fields)) {
                throw new ContextDenied();
            }
        }
        $row = $db->selectOne(<<<'SQL'
            SELECT s.id AS session_id, a.id AS assignment_id, f.org_scope_epoch, h.hierarchy_epoch, r.code AS role_slug,
                   g.field_policy_json, g.fls_overrides, e.payload_jcs, e.ed25519_sig, e.key_id
              FROM access.active_role_sessions s
              JOIN access.user_role_assignments a ON a.id = s.assignment_id
                  AND (a.company_id, a.principal_type, a.principal_id, a.role_id)
                      = (s.company_id, s.principal_type, s.principal_id, s.active_role_id)
              JOIN access.roles r ON r.id = s.active_role_id AND r.account_id = s.account_id
              JOIN access.role_permissions g ON g.account_id = s.account_id AND g.role_id = r.id
              JOIN access.epoch_fence f ON (f.company_id, f.principal_type, f.principal_id)
                  = (s.company_id, s.principal_type, s.principal_id)
              JOIN org.tree_meta h ON h.id = 1
              JOIN org.entitlement_cache e ON e.id = 1 AND e.account_id = s.account_id
             WHERE s.account_id = ? AND s.company_id = ? AND s.bound_company_id = s.company_id
               AND s.principal_type = 'user' AND s.principal_id = ? AND s.user_id = s.principal_id
               AND s.channel = 'web_session' AND s.session_key = ? AND s.active_role_id = ?
               AND s.invalidated_at IS NULL AND (s.expires_at IS NULL OR s.expires_at > clock_timestamp())
               AND a.revoked_at IS NULL AND (a.expires_at IS NULL OR a.expires_at > clock_timestamp())
               AND r.azguard_panel = 'crm' AND NOT r.is_archived AND r.deleted_at IS NULL
               AND (r.company_id IS NULL OR r.company_id = s.company_id)
               AND r.role_revision = ? AND s.bound_role_revision = r.role_revision AND s.session_epoch = ?
               AND f.access_epoch = ? AND greatest(f.org_scope_epoch, h.hierarchy_epoch) = ?
               AND e.policy_epoch = ? AND e.expires_at > clock_timestamp()
               AND g.permission_key = ? AND g.effect = 'allow' AND g.data_scope = 'company'
               AND (g.company_id IS NULL OR g.company_id = s.company_id)
               AND g.abac_caveat IS NULL AND g.allowed_stage_ids IS NULL
            SQL, [
                $actor->accountId(), $actor->companyId(), $actor->actorId(), $actor->sessionKey(), $actor->roleId(),
                $actor->roleRevision(), $actor->sessionEpoch(), $actor->accessEpoch(), $actor->orgEpoch(),
                $actor->policyEpoch(), self::PERMISSION,
            ], false);
        if ($row === null) {
            throw new ContextDenied();
        }
        $policies = [json_decode($row->field_policy_json, true, flags: JSON_THROW_ON_ERROR)];
        if ($row->fls_overrides !== '{}') {
            $policies[] = json_decode($row->fls_overrides, true, flags: JSON_THROW_ON_ERROR);
        }
        $nodeProjection = $path !== '/api/v1/drives' && !str_ends_with($path, '/record-view') && !self::isUpload($method, $path);
        $projection = $nodeProjection ? self::NODE_FIELDS : self::FIELDS;
        foreach ($policies as $definition) {
            $fields = ResolvedFieldPolicy::resolve($projection, $definition);
            foreach ($projection as $field) {
                if (!$fields->mode($field)->covers(FieldPolicyMode::ReadOnly)) {
                    throw new ContextDenied();
                }
            }
            if ($nodeProjection) {
                // NodeResource includes open objects. A finite list of allowed
                // fields cannot authorize their arbitrary descendants.
                if (!in_array($definition['default_mode'] ?? null, ['read_only', 'read_write'], true)) {
                    $covered = [];
                    foreach ($definition['patterns'] ?? [] as $pattern) {
                        if (in_array($pattern['mode'] ?? null, ['read_only', 'read_write'], true)) {
                            $covered[] = $pattern['glob'] ?? null;
                        }
                    }
                    if (array_diff(['properties.*', 'presentation.viewer.props.*', 'presentation.capabilities.*', 'abilities.*'], $covered)) {
                        throw new ContextDenied();
                    }
                }
                foreach ($definition['fields'] ?? [] as $field => $rule) {
                    if (self::nodeNestedField($field) && !in_array($rule['mode'] ?? null, ['read_only', 'read_write'], true)) {
                        throw new ContextDenied();
                    }
                }
                foreach ($definition['patterns'] ?? [] as $pattern) {
                    if (!in_array($pattern['mode'] ?? null, ['read_only', 'read_write'], true)) {
                        throw new ContextDenied();
                    }
                }
                if (array_any($definition['explicit_deny'] ?? [], self::nodeNestedField(...))) {
                    throw new ContextDenied();
                }
            }
        }

        $versions = [
            'session_id' => $row->session_id, 'assignment_id' => $row->assignment_id,
            'role_revision' => $actor->roleRevision(), 'session_epoch' => $actor->sessionEpoch(),
            'access_epoch' => $actor->accessEpoch(), 'org_scope_epoch' => (int) $row->org_scope_epoch,
            'hierarchy_epoch' => (int) $row->hierarchy_epoch, 'policy_epoch' => $actor->policyEpoch(),
        ];
        if ($method !== 'GET' || $path !== '/api/v1/drives') {
            $versions += ['org_epoch' => $actor->orgEpoch(), 'role_slug' => $row->role_slug];
        }

        $canCreate = self::isCreatePreview($method, $path) && $this->canWriteFields($db, $actor, ['name', 'parent_id']);

        return [$versions, $row, $canCreate];
    }

    /** @param list<string> $fields */
    private function canWriteFields(Connection $db, AccessProof $actor, array $fields): bool
    {
        if (!(new WorkspaceAccess($db, $actor))->companyScope('files.objects.write')) {
            return false;
        }
        $grants = $db->table('access.role_permissions')->where('account_id', $actor->accountId())
            ->where('role_id', $actor->roleId())->where('permission_key', 'files.objects.write')
            ->where('effect', 'allow')->where('data_scope', 'company')
            ->where(static fn ($grant) => $grant->whereNull('company_id')->orWhere('company_id', $actor->companyId()))
            ->whereNull('abac_caveat')->whereNull('allowed_stage_ids')->get(['field_policy_json', 'fls_overrides']);
        if ($grants->count() !== 1) {
            return false;
        }
        $grant = $grants->first();
        $policies = [$grant->field_policy_json];
        if ($grant->fls_overrides !== '{}') {
            $policies[] = $grant->fls_overrides;
        }
        try {
            foreach ($policies as $definition) {
                $resolved = ResolvedFieldPolicy::resolve($fields, json_decode($definition, true, flags: JSON_THROW_ON_ERROR));
                foreach ($fields as $field) {
                    if (!$resolved->mode($field)->covers(FieldPolicyMode::ReadWrite)) {
                        return false;
                    }
                }
            }
        } catch (\InvalidArgumentException|\JsonException) {
            return false;
        }

        return true;
    }

    private static function nodeNestedField(string $field): bool
    {
        return array_any(['properties.', 'presentation.viewer.props.', 'presentation.capabilities.', 'abilities.'],
            static fn (string $prefix): bool => str_starts_with($field, $prefix));
    }

}
