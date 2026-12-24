<?php

declare(strict_types=1);

namespace App\Tenancy;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Signing\WireSignatureVerifier;
use FlexChassis\Wire\Signing\WireSigner;
use FlexChassis\Wire\Signing\WireContextHeader;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Kernel\Scope\ScopeMode;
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
    private const string RESOLVE = '/internal/v1/files/nodes/resolve-pointer';
    private const string RETAIN = '/internal/v1/files/revisions/retain';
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

    private const array EXTENSIONS = [
        'inspector' => ['capabilities', 'sections'],
        'properties' => ['sections.properties', 'sections.properties.inherits', 'sections.properties.createdAt'],
        'access' => ['sections.access', 'sections.access.kind', 'sections.access.role', 'sections.access.expiresAt'],
        'activity' => ['sections.activity', 'sections.activity.items', 'sections.activity.items.id', 'sections.activity.items.verb', 'sections.activity.items.createdAt', 'sections.activity.nextCursor'],
        'preview' => ['sections.preview', 'sections.preview.available'],
        'grants_section' => ['sections.grants', 'sections.grants.available'],
        'shares_section' => ['sections.shares', 'sections.shares.available'],
        'move_preview' => ['move', 'move.conflicts', 'move.aclChanges', 'move.aclChanges.inherits', 'move.aclChanges.directRetained', 'move.aclChanges.inheritedLost', 'move.aclChanges.inheritedGained', 'move.aclChanges.expandedSubjects', 'move.sourceEtag', 'move.targetEtag', 'move.confirmation'],
        'revisions' => ['revisions', 'revisions.id', 'revisions.number', 'revisions.size_bytes', 'revisions.mime', 'revisions.declared_mime', 'revisions.sha256', 'revisions.scan_status', 'revisions.keep_forever', 'revisions.is_head', 'revisions.created_by', 'revisions.created_at'],
        'grants' => ['grants', 'grants.id', 'grants.node_id', 'grants.subject', 'grants.subject.type', 'grants.subject.id', 'grants.role', 'grants.role_version', 'grants.scope', 'grants.expires_at', 'grants.created_by', 'grants.created_at'],
        'shares' => ['shares', 'shares.id', 'shares.node_id', 'shares.role', 'shares.role_version', 'shares.audience', 'shares.scope', 'shares.expires_at', 'shares.max_uses', 'shares.use_count', 'shares.has_password', 'shares.token_generation', 'shares.version', 'shares.etag', 'shares.created_by', 'shares.created_at'],
    ];

    private const array EDITOR_FIELDS = [
        'state' => [
            'kind', 'nodeId', 'type', 'mode',
            'version', 'head', 'head.revisionId', 'head.version',
            'head.checkpointVersion', 'pin', 'pin.revisionId', 'pin.version',
            'capabilities',
        ],
        'content' => [
            'document', 'document.content',
        ],
        'revisions' => [
            'document', 'document.revisions', 'document.revisions.id', 'document.revisions.number',
            'document.revisions.schema_version', 'document.revisions.collab_protocol', 'document.revisions.collab_state_format', 'document.revisions.type',
            'document.revisions.collab_epoch', 'document.revisions.label', 'document.revisions.is_autosave', 'document.revisions.keep_forever',
            'document.revisions.content_hash', 'document.revisions.is_head', 'document.revisions.created_by', 'document.revisions.created_at',
        ],
        'comments' => [
            'document', 'document.comment', 'document.comment.id', 'document.comment.node_id',
            'document.comment.parent_id', 'document.comment.actor_id', 'document.comment.body', 'document.comment.version',
            'document.comment.created_at', 'document.comment.edited_at', 'document.comment.resolved_at', 'document.comment.archived_at',
            'document.comment.anchor', 'document.comment.anchor.id', 'document.comment.anchor.generation', 'document.comment.anchor.source_position',
            'document.comment.anchor.schema_version', 'document.comment.anchor.block_id', 'document.comment.anchor.selector_kind', 'document.comment.anchor.selector_payload',
            'document.comment.anchor.quote_text', 'document.comment.anchor.state', 'document.comment.anchor.version',
        ],
        'pin' => [
            'document', 'document.pin', 'document.pin.revision_id', 'document.pin.reason',
            'document.pin.source_generation', 'document.pin.source_position', 'document.pin.pinned_at', 'document.pin.expires_at',
        ],
        'docx' => [
            'document', 'document.docx', 'document.docx.id', 'document.docx.kind',
            'document.docx.state', 'document.docx.source_generation', 'document.docx.source_position', 'document.docx.error_code',
        ],
        'sheets' => [
            'sheet', 'sheet.marker', 'sheet.marker.generation', 'sheet.marker.position',
            'sheet.marker.sha256', 'sheet.ranges', 'sheet.pv', 'sheet.pv.global',
            'sheet.pv.drive', 'sheet.pv.node', 'sheet.pv.subject',
        ],
    ];

    private const array INSPECTOR_READ_HINTS = ['properties', 'access', 'activity', 'preview', 'grants', 'shares', 'revisions'];
    private const array INSPECTOR_WRITE_FIELDS = [
        'move' => ['parent_id', 'name'],
        'copy' => ['parent_id', 'name'],
        'trash' => ['trashed_at'],
        'revision_add' => ['revisions.file'],
        'revision_restore' => ['file.revision_id'],
        'grant_add' => ['grants.subject.type', 'grants.subject.id', 'grants.role', 'grants.scope', 'grants.expires_at'],
        'grant_revoke' => ['grants.id'],
        'share_add' => ['shares.role', 'shares.audience', 'shares.scope', 'shares.expires_at'],
        'share_revoke' => ['shares.id'],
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
                || $request->getRequestUri() !== self::PATH || (!$request->isSecure() && !$this->app->environment('local'))
                || strlen($body) > 4096 || $this->jcs->canonicalize($body, zeroFloat: true) !== $body
                || count($request->headers->all('Authorization')) !== 1
                || count($request->headers->all('FlexCrm-Admission-Sig')) !== 1
                || preg_match('/\ABearer ([a-zA-Z0-9._-]{1,16384})\z/', (string) $request->header('Authorization'), $auth) !== 1) {
                throw new ContextDenied();
            }
            $candidate = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
            if (in_array($candidate['path'] ?? null, [self::RESOLVE, self::RETAIN], true)) {
                return $this->admitPointer($request, $candidate, $body, $auth[1]);
            }
            (new WireSignatureVerifier($this->keys))->verify('files', $request->header('FlexCrm-Admission-Sig'),
                "flexcrm:files-drive:challenge:v1\n".$body);
            $challenge = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
            $wireObject = json_decode($body, false, flags: JSON_THROW_ON_ERROR);
            $now = (int) (microtime(true) * 1000);
            $method = $challenge['method'] ?? null;
            $path = $challenge['path'] ?? null;
            $capability = is_string($method) && is_string($path) ? self::capability($method, $path) : null;
            if (!is_array($challenge) || $capability === null || count($challenge) !== ($method === 'GET' ? 16 : 18) + (self::isInspector($method, $path) ? 1 : 0)
                || (self::isInspector($method, $path) && (!is_array($wireObject->inspector_sections ?? null)
                    || !self::validSections($challenge['inspector_sections'] ?? null)))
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
                || (self::isAbilities($method, $path) && $challenge['query_sha256'] !== hash('sha256', ''))
                || ((self::editorRead($method, $path) || self::editorWrite($method, $path))
                    && !($method === 'GET' && preg_match('#/(?:revision-state|history-edits|revision-pins|comments|revisions|projection|ai/sessions(?:/[0-9a-f-]{36})?)\z#D', $path))
                    && $challenge['query_sha256'] !== hash('sha256', ''))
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

    /** Verify a caller's signed preflight here. The SPA credential never travels with the Files request. */
    private function admitPointer(Request $request, array $input, string $body, string $credential): Selection
    {
        $issuer = $input['issuer'] ?? null;
        if (count($input) !== 7 || !in_array($issuer, ['crm', 'messenger'], true)
            || ($input['audience'] ?? null) !== 'crm' || !UuidV7::isValid($input['operation_id'] ?? '')
            || !WireSignatureVerifier::hasValidSyntax($input['signature'] ?? '')
            || !hash_equals(hash('sha256', $credential), $input['credential_sha256'] ?? '')) {
            throw new ContextDenied();
        }
        (new WireSignatureVerifier($this->keys))->verify($issuer, $request->header('FlexCrm-Admission-Sig'),
            "flexcrm:files-drive:wire:v1\n".$body);
        $config = new WireHeaderConfig('FlexCrm', 'crm', ['central', 'crm', 'files', 'messenger'], 'central',
            signatureSuffix: 'Context-Sig', scopeIdClaim: 'company_id', scopeModeClaim: 'company_mode');
        $context = (new WireContextHeader($config, $this->jcs))->decode($input['context'], false);
        $now = (int) (microtime(true) * 1000);
        $expires = $context->issuedAtUnixMs + 3000;
        WireDeadlineBudget::admitInbound($expires - $now);
        $budget = WireDeadlineBudget::start($expires - $now);
        if ($context->issuerCell !== $issuer || $context->audienceCell !== 'files'
            || $context->scopeMode !== ScopeMode::Scoped || $context->issuedAtUnixMs > $now
            || !$this->app->make(CacheManager::class)->store('central')->add(
                'files-drive:wire:v1:'.$issuer.':'.$context->nonce, true, 65)) {
            throw new ContextDenied();
        }
        $claims = json_decode(sodium_base642bin(explode('.', $credential)[1] ?? '', SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING),
            true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($claims) || array_diff(array_keys($claims), [
            'iss', 'sub', 'aud', 'jti', 'iat', 'exp', 'rev_epoch', 'acc_rev_epoch', 'pol_epoch',
        ]) || ($claims['aud'] ?? null) !== $context->accountId || ($claims['sub'] ?? null) !== $context->actorId
            || ($claims['pol_epoch'] ?? null) !== $context->policyEpoch) {
            throw new ContextDenied();
        }
        $request->headers->set('FlexCrm-Company-Id', $context->scopeId);
        $request->headers->set('FlexCrm-Active-Role', $context->activeRoleId);
        $selection = $this->app->make(SpaAssertionHttpAdmission::class)->admit($request, $credential);
        $actor = $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE);
        if (!$actor instanceof AccessProof || $actor->principalType() !== 'spa' || $actor->sessionKey() === null
            || $selection->expectedBinding?->resourceRef !== 'account:'.$context->accountId
            || $selection->expectedBinding->incarnation !== $context->incarnation
            || $actor->accountId() !== $context->accountId || $actor->companyId() !== $context->scopeId
            || $actor->actorId() !== $context->actorId || $actor->roleId() !== $context->activeRoleId
            || $actor->accessEpoch() !== $context->accessEpoch || $actor->orgEpoch() !== $context->orgEpoch
            || $actor->roleRevision() !== $context->roleRevision || $actor->policyEpoch() !== $context->policyEpoch) {
            throw new ContextDenied();
        }
        $digest = hash('sha256', implode("\n", [$input['path'], $input['context'], $input['signature'], $input['operation_id']]));
        $request->attributes->set(self::class, [[
            'method' => 'POST', 'path' => $input['path'], 'nonce' => $context->nonce,
            'role_slug' => $context->activeRoleSlug,
        ], $digest, min($expires, $claims['exp'] * 1000), $budget]);

        return $selection;
    }

    public function __invoke(Request $request, FlexCrmTenantSqlTransaction $transaction, SignedSnapshotVerifier $verifier): Response
    {
        try {
            [$challenge, $digest, $expires, $budget] = $request->attributes->get(self::class);
            $actor = $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE);
            $frame = $this->app->make(OrgScopeFacility::ACTIVE);
            if ((!in_array($challenge['path'], [self::RESOLVE, self::RETAIN], true)
                    && $frame->recoveryGeneration !== $challenge['recovery_generation'])
                || !$frame->recoveryGeneration || !$budget->remainingMs()) {
                throw new ContextDenied();
            }
            // Read only from this frame. Mounted verification and signing keys are used after commit.
            [$versions, $snapshot, $canCreate, $inspectorHints, $canEditDocument] = $transaction->run(fn (Connection $db) => $this->readAuthority($db, $actor, $budget, self::capability($challenge['method'], $challenge['path']), $challenge['method'], $challenge['path'], $challenge['inspector_sections'] ?? []));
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
            } elseif (self::isCreateProjection($challenge['method'], $challenge['path'])) {
                $proof['create_projection'] = $canCreate;
            }
            if (self::requiresSeat($challenge['method'], $challenge['path'])) {
                $seat = $this->activeSeat($actor);
                if ($seat === null) {
                    throw new ContextDenied();
                }
                $proof['seat'] = $seat;
            }
            if ($canEditDocument) {
                try {
                    $seat = $this->activeSeat($actor);
                } catch (Throwable) {
                    $seat = null;
                }
                if ($seat !== null) {
                    $proof['capability'] = 'office_files.company_drive.write';
                    $proof['seat'] = $seat;
                }
            }
            if (self::isInspector($challenge['method'], $challenge['path'])) {
                if (array_diff($inspectorHints, self::INSPECTOR_READ_HINTS)) {
                    try {
                        $seat = $this->activeSeat($actor);
                    } catch (Throwable) {
                        $seat = null;
                    }
                    if ($seat === null) {
                        $inspectorHints = array_values(array_intersect($inspectorHints, self::INSPECTOR_READ_HINTS));
                    }
                }
                $proof['inspector_hints'] = $inspectorHints;
            }
            if (!$budget->remainingMs() || $expires <= microtime(true) * 1000) {
                throw new ContextDenied();
            }
            $domain = "flexcrm:files-drive:proof:v1\n";
            if (in_array($challenge['path'], [self::RESOLVE, self::RETAIN], true)) {
                if ($challenge['role_slug'] !== $versions['role_slug']) {
                    throw new ContextDenied();
                }
                unset($proof['nonce'], $proof['challenge_sha256']);
                $proof['wire_sha256'] = $digest;
                $proof['recovery_generation'] = $frame->recoveryGeneration;
                $domain = "flexcrm:files-drive:wire-proof:v1\n";
            }
            $body = $this->jcs->canonicalizeValue($proof, zeroFloat: true);

            return new Response($body, 200, [
                'Content-Type' => 'application/json', 'Cache-Control' => 'no-store',
                'FlexCrm-Admission-Sig' => (new WireSigner($this->keys))->sign('crm', $domain.$body),
            ]);
        } catch (Throwable) {
            return new Response('', 403, ['Cache-Control' => 'no-store']);
        } finally {
            $request->attributes->remove(self::class);
        }
    }

    /** Seat verification performs cache I/O after the authority transaction ends. */
    private function activeSeat(AccessProof $actor): ?array
    {
        $seat = $this->app->make(SignedTariffGate::class)->requireAppSeat(
            $actor->accountId(), $actor->actorId(), 'plan:base', SignedTariffGate::INTENT_MUTATE,
        );
        if (($seat['allowed'] ?? null) !== true || ($seat['is_read_only_degraded'] ?? null) !== false
            || ($seat['seat_status'] ?? null) !== 'active' || ($seat['slot_key'] ?? null) !== 'plan:base'
            || !is_int($seat['pool_epoch'] ?? null) || $seat['pool_epoch'] < 1
            || ($seat['policy_epoch'] ?? null) !== $actor->policyEpoch()) {
            return null;
        }

        return ['slot' => 'plan:base', 'active' => true, 'pool_epoch' => $seat['pool_epoch'],
            'policy_epoch' => $seat['policy_epoch']];
    }

    private static function capability(string $method, string $path): ?string
    {
        $uuid = '[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}';
        if (self::editorRead($method, $path)) {
            return 'office_files.company_drive.read';
        }
        if (self::editorWrite($method, $path)) {
            return 'office_files.company_drive.write';
        }
        if ($method === 'POST' && ($path === self::RESOLVE
            || preg_match("#\\A/api/v1/files/nodes/$uuid/resolve-pointer\\z#D", $path))) {
            return 'office_files.company_drive.read';
        }
        if ($method === 'GET' && preg_match("#\\A/(?:api/v1/files/nodes/$uuid/inspector|api/vaulter/v1/(?:drives/$uuid/trash|nodes/$uuid/(?:grants|shares|abilities)|files/$uuid/revisions(?:/$uuid/download)?))\\z#D", $path)) {
            return 'office_files.company_drive.read';
        }
        if (($method === 'POST' && preg_match("#\\A/api/vaulter/v1/nodes/$uuid/shares\\z#D", $path))
            || ($method === 'DELETE' && preg_match("#\\A/api/vaulter/v1/nodes/$uuid/shares/$uuid\\z#D", $path))) {
            return 'office_files.company_drive.publish';
        }
        if (self::newWrite($method, $path)) {
            return 'office_files.company_drive.write';
        }
        if ($method === 'GET' && (in_array($path, ['/api/v1/drives', '/api/v1/files/drive-page', '/api/v1/files/recent'], true)
            || preg_match("#\\A/api/vaulter/v1/(?:drives/$uuid/(?:nodes|search|starred)|nodes/$uuid|files/$uuid/download)\\z#D", $path))) {
            return 'office_files.company_drive.read';
        }
        if (($method === 'POST' && preg_match("#\\A/api/v1/files/nodes/$uuid/record-view\\z#D", $path))
            || (in_array($method, ['PUT', 'DELETE'], true) && preg_match("#\\A/api/vaulter/v1/nodes/$uuid/star\\z#D", $path))) {
            return 'office_files.company_drive.personal_state';
        }
        if (self::isUpload($method, $path) || ($method === 'POST' && ($path === '/api/v1/drives' || preg_match("#\\A/api/vaulter/v1/drives/$uuid/folders\\z#D", $path)))
            || ($method === 'PATCH' && preg_match("#\\A/api/vaulter/v1/nodes/$uuid\\z#D", $path))) {
            return 'office_files.company_drive.write';
        }

        return null;
    }

    private static function isAbilities(string $method, string $path): bool
    {
        return $method === 'GET' && preg_match('#\A/api/vaulter/v1/nodes/[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}/abilities\z#D', $path) === 1;
    }

    private static function isDocumentToken(string $method, string $path): bool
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

        return ($method === 'POST' && $path === self::RETAIN)
            || ($method === 'PATCH' && preg_match("#\\A/api/vaulter/v1/(?:files|documents)/$uuid/revisions/$uuid\\z#D", $path) === 1)
            || ($method === 'POST' && preg_match("#\\A/(?:api/v1/files/nodes/$uuid/(?:move-preview|move-confirmed)|api/vaulter/v1/(?:nodes/$uuid/(?:copy|trash|restore|grants)|files/$uuid/revisions(?:/$uuid/restore)?))\\z#D", $path) === 1)
            || ($method === 'DELETE' && preg_match("#\\A/api/vaulter/v1/nodes/$uuid/grants/$uuid\\z#D", $path) === 1);
    }

    private static function requiresSeat(string $method, string $path): bool
    {
        return ($method === 'POST' && $path === '/api/v1/drives')
            || self::isUpload($method, $path) || self::newWrite($method, $path) || self::editorWrite($method, $path)
            || self::capability($method, $path) === 'office_files.company_drive.publish';
    }

    private static function isCreateProjection(string $method, string $path): bool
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

    private static function isCreatePreview(string $method, string $path): bool
    {
        return $method === 'GET' && preg_match('#\A/api/vaulter/v1/nodes/[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z#D', $path) === 1;
    }

    private static function isUpload(string $method, string $path): bool
    {
        return ($method === 'POST' && in_array($path, ['/api/v1/files/uploads/tus', '/api/v1/files/uploads/complete'], true))
            || (in_array($method, ['HEAD', 'PATCH'], true) && preg_match('#\A/api/v1/files/uploads/tus/[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z#D', $path) === 1);
    }

    private function readAuthority(Connection $db, AccessProof $actor, WireDeadlineBudget $budget, string $capability, string $method, string $path, array $sections): array
    {
        $db->scalar("SELECT pg_catalog.set_config('statement_timeout', ?, true)", [(string) $budget->statementTimeoutMs()], false);
        if (!(new WorkspaceAccess($db, $actor))->companyScope(self::PERMISSION)) {
            throw new ContextDenied();
        }
        if (in_array($capability, ['office_files.company_drive.write', 'office_files.company_drive.publish'], true)) {
            $fields = self::writeFields($method, $path);
            if (!$this->canWriteFields($db, $actor, $fields, self::newWrite($method, $path) || self::editorWrite($method, $path) || $capability === 'office_files.company_drive.publish')) {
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
        $editorRoute = self::editorRead($method, $path) || self::editorWrite($method, $path);
        $nodeProjection = $editorRoute ? str_ends_with($path, '/documents')
            : ($path !== '/api/v1/drives' && !str_ends_with($path, '/record-view') && !self::isUpload($method, $path));
        $extensions = self::readExtensions($method, $path, $sections);
        $projection = $editorRoute && !$nodeProjection ? $extensions : array_merge($nodeProjection ? self::NODE_FIELDS : self::FIELDS, $extensions);
        if (!self::explicitFields($policies[0], $extensions, FieldPolicyMode::ReadOnly)) {
            throw new ContextDenied();
        }
        foreach ($policies as $definition) {
            if ($editorRoute && !self::opaqueFieldsAllowed($definition, $extensions)) {
                throw new ContextDenied();
            }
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

        $canCreate = (self::isCreatePreview($method, $path) || self::isCreateProjection($method, $path))
            && $this->canWriteFields($db, $actor, ['name', 'parent_id']);

        $inspectorHints = self::isInspector($method, $path) ? $this->inspectorHints($db, $actor, $policies) : [];

        $canEditDocument = self::isDocumentToken($method, $path)
            && $this->canWriteFields($db, $actor, ['document.content'], true);

        return [$versions, $row, $canCreate, $inspectorHints, $canEditDocument];
    }

    /** @param list<string> $fields */
    private function canWriteFields(Connection $db, AccessProof $actor, array $fields, bool $explicit = false): bool
    {
        return self::permitsFields($this->writePolicies($db, $actor), $fields, FieldPolicyMode::ReadWrite, $explicit);
    }

    private function writePolicies(Connection $db, AccessProof $actor): array
    {
        if (!(new WorkspaceAccess($db, $actor))->companyScope('files.objects.write')) {
            return [];
        }
        $grants = $db->table('access.role_permissions')->where('account_id', $actor->accountId())
            ->where('role_id', $actor->roleId())->where('permission_key', 'files.objects.write')
            ->where('effect', 'allow')->where('data_scope', 'company')
            ->where(static fn ($grant) => $grant->whereNull('company_id')->orWhere('company_id', $actor->companyId()))
            ->whereNull('abac_caveat')->whereNull('allowed_stage_ids')->get(['field_policy_json', 'fls_overrides']);
        if ($grants->count() !== 1) {
            return [];
        }
        $grant = $grants->first();
        try {
            $policies = [json_decode($grant->field_policy_json, true, flags: JSON_THROW_ON_ERROR)];
            if ($grant->fls_overrides !== '{}') {
                $policies[] = json_decode($grant->fls_overrides, true, flags: JSON_THROW_ON_ERROR);
            }
            if (!array_all($policies, static fn ($policy): bool => is_array($policy))) {
                return [];
            }

            return $policies;
        } catch (\JsonException) {
            return [];
        }
    }

    private static function permitsFields(array $policies, array $fields, FieldPolicyMode $mode, bool $explicit = true): bool
    {
        if (!$policies || ($explicit && !self::explicitFields($policies[0], $fields, $mode))) {
            return false;
        }
        $schema = $fields;
        if ($explicit) {
            foreach ($fields as $field) {
                while (($dot = strrpos($field, '.')) !== false) {
                    $field = substr($field, 0, $dot);
                    $schema[] = $field;
                }
            }
        }
        try {
            foreach ($policies as $definition) {
                if (!self::opaqueFieldsAllowed($definition, $fields)) {
                    return false;
                }
                $resolved = ResolvedFieldPolicy::resolve(array_unique($schema), $definition);
                foreach ($fields as $field) {
                    if (!$resolved->mode($field)->covers($mode)) {
                        return false;
                    }
                }
            }
        } catch (\InvalidArgumentException|\TypeError) {
            return false;
        }

        return true;
    }

    /** Hints are computed from the same authority snapshot; they cannot authorize a command. */
    private function inspectorHints(Connection $db, AccessProof $actor, array $readPolicies): array
    {
        $hints = [];
        foreach (self::INSPECTOR_READ_HINTS as $hint) {
            $fields = match ($hint) {
                'grants' => array_merge(self::EXTENSIONS['grants_section'], self::EXTENSIONS['grants']),
                'shares' => array_merge(self::EXTENSIONS['shares_section'], self::EXTENSIONS['shares']),
                default => self::EXTENSIONS[$hint],
            };
            if (self::permitsFields($readPolicies, $fields, FieldPolicyMode::ReadOnly)) {
                $hints[] = $hint;
            }
        }
        $writePolicies = $this->writePolicies($db, $actor);
        foreach (self::INSPECTOR_WRITE_FIELDS as $hint => $fields) {
            $readFields = match ($hint) {
                'move' => self::EXTENSIONS['move_preview'],
                'revision_add', 'revision_restore' => self::EXTENSIONS['revisions'],
                'grant_add', 'grant_revoke' => self::EXTENSIONS['grants'],
                'share_add', 'share_revoke' => self::EXTENSIONS['shares'],
                default => [],
            };
            if (self::permitsFields($readPolicies, $readFields, FieldPolicyMode::ReadOnly)
                && self::permitsFields($writePolicies, $fields, FieldPolicyMode::ReadWrite)) {
                $hints[] = $hint;
            }
        }

        return $hints;
    }

    private static function isInspector(string $method, string $path): bool
    {
        return $method === 'GET' && preg_match('#\A/api/v1/files/nodes/[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}/inspector\z#D', $path) === 1;
    }

    private static function validSections(mixed $sections): bool
    {
        return is_array($sections) && array_is_list($sections) && $sections !== []
            && array_all($sections, static fn ($section) => in_array($section, ['properties', 'access', 'activity', 'grants', 'shares', 'preview'], true))
            && count(array_unique($sections)) === count($sections);
    }

    private static function explicitFields(array $definition, array $fields, FieldPolicyMode $mode): bool
    {
        foreach ($fields as $field) {
            $rule = $definition['fields'][$field]['mode'] ?? null;
            if ($rule !== 'read_write' && ($mode !== FieldPolicyMode::ReadOnly || $rule !== 'read_only')) {
                return false;
            }
        }

        return true;
    }

    private static function readExtensions(string $method, string $path, array $sections): array
    {
        if (self::editorRead($method, $path) || self::editorWrite($method, $path)) {
            return match (true) {
                str_contains($path, '/api/v1/sheets/') => self::EDITOR_FIELDS['sheets'],
                str_ends_with($path, '/revision-state') => array_merge(
                    self::EDITOR_FIELDS['state'], self::EDITOR_FIELDS['pin'],
                    ['document.revisions', 'document.revisions.id', 'document.revisions.number'],
                ),
                str_ends_with($path, '/history-edits') => self::EDITOR_FIELDS['revisions'],
                str_ends_with($path, '/revision-pins') => self::EDITOR_FIELDS['pin'],
                str_contains($path, '/comments') => self::EDITOR_FIELDS['comments'],
                str_contains($path, '/revision-pins/') => self::EDITOR_FIELDS['pin'],
                str_contains($path, '/docx/') => array_merge(self::EDITOR_FIELDS['docx'], self::EDITOR_FIELDS['content']),
                str_ends_with($path, '/revisions') => self::EDITOR_FIELDS['revisions'],
                str_contains($path, '/revisions/') => array_values(array_unique(array_merge(self::EDITOR_FIELDS['revisions'], self::EDITOR_FIELDS['content']))),
                default => self::EDITOR_FIELDS['content'],
            };
        }
        if (self::isInspector($method, $path)) {
            $fields = self::EXTENSIONS['inspector'];
            foreach ($sections as $section) {
                $key = in_array($section, ['grants', 'shares'], true) ? $section.'_section' : $section;
                $fields = array_merge($fields, self::EXTENSIONS[$key]);
            }

            return $fields;
        }
        if (str_ends_with($path, '/move-preview')) {
            return self::EXTENSIONS['move_preview'];
        }
        if (str_contains($path, '/revisions') || str_ends_with($path, '/resolve-pointer')) {
            return self::EXTENSIONS['revisions'];
        }
        if (str_contains($path, '/grants')) {
            return self::EXTENSIONS['grants'];
        }
        if (str_contains($path, '/shares')) {
            return self::EXTENSIONS['shares'];
        }

        return [];
    }

    private static function writeFields(string $method, string $path): array
    {
        return match (true) {
            str_contains($path, '/api/v1/sheets/') => ['sheet.commands'],
            str_ends_with($path, '/documents') => ['name', 'parent_id', 'document.type', 'document.content'],
            str_ends_with($path, '/comments') => ['document.comment.body', 'document.comment.anchor'],
            str_ends_with($path, '/resolution') => ['document.comment.resolved'],
            str_contains($path, '/revision-pins/') => ['document.pin.revision_id'],
            str_contains($path, '/ai/') => ['document.content'],
            str_ends_with($path, '/docx/import') => ['document.docx.file'],
            $path === self::RETAIN, $method === 'PATCH' && str_contains($path, '/revisions/') => ['revisions.keep_forever'],
            str_ends_with($path, '/move-preview'), str_ends_with($path, '/move-confirmed') => self::INSPECTOR_WRITE_FIELDS['move'],
            str_ends_with($path, '/copy') => self::INSPECTOR_WRITE_FIELDS['copy'],
            str_ends_with($path, '/trash') => self::INSPECTOR_WRITE_FIELDS['trash'],
            str_ends_with($path, '/revisions') => self::INSPECTOR_WRITE_FIELDS['revision_add'],
            str_contains($path, '/revisions/') && str_ends_with($path, '/restore') => self::INSPECTOR_WRITE_FIELDS['revision_restore'],
            str_ends_with($path, '/restore') => ['parent_id', 'name', 'restore.on_conflict'],
            str_ends_with($path, '/grants') => self::INSPECTOR_WRITE_FIELDS['grant_add'],
            str_contains($path, '/grants/') => self::INSPECTOR_WRITE_FIELDS['grant_revoke'],
            str_ends_with($path, '/shares') => self::INSPECTOR_WRITE_FIELDS['share_add'],
            str_contains($path, '/shares/') => self::INSPECTOR_WRITE_FIELDS['share_revoke'],
            $method === 'POST' && $path === '/api/v1/drives' => ['name'],
            $method === 'PATCH' && !self::isUpload($method, $path) => ['name'],
            default => ['name', 'parent_id'],
        };
    }

    /** An opaque, owner-validated DTO cannot be safely projected when descendants are denied. */
    private static function opaqueFieldsAllowed(array $definition, array $fields): bool
    {
        $opaque = array_intersect($fields, ['document.content', 'document.comment.anchor.selector_payload', 'document.comment.anchor', 'sheet.ranges', 'sheet.commands']);
        foreach ($opaque as $root) {
            $nested = static fn (string $field): bool => str_starts_with($field, $root.'.');
            if (array_any($definition['explicit_deny'] ?? [], $nested)) {
                return false;
            }
            foreach ($definition['fields'] ?? [] as $field => $rule) {
                if ($nested($field) && !in_array($rule['mode'] ?? null, ['read_only', 'read_write'], true)) {
                    return false;
                }
            }
            foreach ($definition['patterns'] ?? [] as $pattern) {
                if (!in_array($pattern['mode'] ?? null, ['read_only', 'read_write'], true)) {
                    return false;
                }
            }
        }

        return true;
    }

    private static function nodeNestedField(string $field): bool
    {
        return array_any(['properties.', 'presentation.viewer.props.', 'presentation.capabilities.', 'abilities.'],
            static fn (string $prefix): bool => str_starts_with($field, $prefix));
    }

}
