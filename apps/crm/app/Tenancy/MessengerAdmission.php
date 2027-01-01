<?php

declare(strict_types=1);

namespace App\Tenancy;

use Flex\Kernel\Identifiers\UuidV7;
use Flex\Runtime\FileSecrets;
use Flex\Runtime\Tenancy\ActiveScopeFrame;
use Flex\Wire\Client\WireDeadlineBudget;
use Flex\Kernel\Json\JcsCanonicalizer;
use Flex\Wire\Signing\WireSignatureVerifier;
use Flex\Wire\Signing\WireSigner;
use FlexCrm\Modules\Access\Application\Workspace\WorkspaceAccess;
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

final readonly class MessengerAdmission
{
    public const string PATH = '/internal/v1/access/messenger-admission';
    public const string FEED_PATH = '/internal/v1/access/feed-admission';
    private const string FEED_READ = 'feed.post.view';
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
            $peer = match ($request->getRequestUri()) {
                self::PATH => 'messenger',
                self::FEED_PATH => 'feed',
                default => throw new ContextDenied(),
            };
            $body = $request->getContent();
            if ($request->getRealMethod() !== 'POST' || $request->method() !== 'POST'
                || (!$request->isSecure() && !$this->app->environment('local'))
                || strlen($body) > 4096 || $this->jcs->canonicalize($body, zeroFloat: true) !== $body
                || count($request->headers->all('Authorization')) !== 1
                || count($request->headers->all('FlexCrm-Admission-Sig')) !== 1
                || preg_match('/\ABearer ([a-zA-Z0-9._-]{1,16384})\z/', (string) $request->header('Authorization'), $auth) !== 1) {
                throw new ContextDenied();
            }
            (new WireSignatureVerifier($this->keys))->verify($peer, $request->header('FlexCrm-Admission-Sig'),
                "flexcrm:{$peer}:challenge:v1\n".$body);
            $challenge = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
            $now = (int) (microtime(true) * 1000);
            if (!is_array($challenge) || count($challenge) !== 19
                || ($challenge['issuer'] ?? null) !== $peer || ($challenge['audience'] ?? null) !== 'crm'
                || !is_int($challenge['issued_ms'] ?? null) || $challenge['issued_ms'] > $now
                || ($challenge['expires_ms'] ?? null) !== $challenge['issued_ms'] + 3000
                || !hash_equals(hash('sha256', $auth[1]), $challenge['credential_sha256'] ?? '')
                || !UuidV7::isValid($challenge['account_id'] ?? '') || !UuidV7::isValid($challenge['company_id'] ?? '')
                || !UuidV7::isValid($challenge['role_id'] ?? '')
                || ($challenge['resource_ref'] ?? null) !== 'account:'.$challenge['account_id']
                || !is_string($challenge['incarnation'] ?? null) || !is_string($challenge['recovery_generation'] ?? null)
                || !preg_match('/\A[0-9a-f]{64}\z/', $challenge['nonce'] ?? '')
                || !is_string($challenge['method'] ?? null) || !is_string($challenge['path'] ?? null)
                || ($permission = self::permission($challenge['method'], $challenge['path'], $peer)) === null) {
                throw new ContextDenied();
            }
            $parts = [$challenge['method'], $challenge['path']];
            foreach (['query_sha256', 'body_sha256', 'if_match_sha256', 'idempotency_key_sha256'] as $name) {
                if (!preg_match('/\A[0-9a-f]{64}\z/', $challenge[$name] ?? '')) {
                    throw new ContextDenied();
                }
                $parts[] = $challenge[$name];
            }
            if (($challenge['request_sha256'] ?? null) !== hash('sha256', implode("\n", $parts))
                || ($challenge['method'] === 'GET' && $challenge['body_sha256'] !== hash('sha256', ''))
                || ($permission === self::INBOX_MANAGE && ($challenge['body_sha256'] !== hash('sha256', '{}')
                    || $challenge['query_sha256'] !== hash('sha256', '')))
                || (str_starts_with($challenge['path'], '/broadcasting/') && $challenge['query_sha256'] !== hash('sha256', ''))) {
                throw new ContextDenied();
            }
            $remaining = $challenge['expires_ms'] - $now;
            WireDeadlineBudget::admitInbound($remaining);
            $budget = WireDeadlineBudget::start($remaining);
            $store = $this->app->make(CacheManager::class)->store('central');
            if (!$store->add($peer.':nonce:v1:'.$challenge['nonce'], true, 65)) {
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
            $request->attributes->set(self::class, [$challenge, hash('sha256', $body), $expires, $budget, $permission]);

            return $selection;
        } catch (Throwable) {
            throw new ContextDenied();
        }
    }

    public function __invoke(Request $request, FlexCrmTenantSqlTransaction $transaction, SignedSnapshotVerifier $verifier): Response
    {
        try {
            [$challenge, $digest, $expires, $budget, $permission] = $request->attributes->get(self::class);
            $actor = $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE);
            $frame = $this->app->make(ActiveScopeFrame::class);
            if ($frame->recoveryGeneration !== $challenge['recovery_generation'] || !$budget->remainingMs()) {
                throw new ContextDenied();
            }
            // Read only from this frame. Mounted verification and signing keys are used after commit.
            $resolve = self::isResolve($challenge['path']);
            $attach = $permission === self::SEND && str_ends_with($challenge['path'], '/attachments');
            [$versions, $snapshot, $additional] = $transaction->run(
                fn (Connection $db) => $this->readAuthority($db, $actor, $budget, $permission, $resolve, $attach),
            );
            $policy = $verifier->verify($actor->accountId(), $snapshot->payload_jcs, $snapshot->ed25519_sig, $snapshot->key_id);
            $peer = $challenge['issuer'];
            $feature = $peer === 'feed' ? 'soc.feed.enabled' : 'comms.messenger.enabled';
            $slot = $policy->slots->{'base:plan'};
            $now = time();
            if ($policy->policy_epoch !== $actor->policyEpoch() || strtotime($policy->issued_at) > $now
                || (!self::isInbox($permission) && ($policy->features->{$feature} ?? null) !== true)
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

            $body = $this->jcs->canonicalizeValue([
                'issuer' => 'crm', 'audience' => $peer, 'permission' => $permission,
                'active_role_slug' => $snapshot->active_role_slug,
                'nonce' => $challenge['nonce'], 'challenge_sha256' => $digest, 'expires_ms' => $expires,
                'actor_id' => $actor->actorId(), 'versions' => $versions,
                ...(($resolve || $attach) ? ['additional_permissions' => $additional] : []),
            ], zeroFloat: true);

            return new Response($body, 200, [
                'Content-Type' => 'application/json', 'Cache-Control' => 'no-store',
                'FlexCrm-Admission-Sig' => (new WireSigner($this->keys))->sign('crm', "flexcrm:{$peer}:proof:v1\n".$body),
            ]);
        } catch (Throwable) {
            return new Response('', 403, ['Cache-Control' => 'no-store']);
        } finally {
            $request->attributes->remove(self::class);
        }
    }

    private function readAuthority(Connection $db, AccessProof $actor, WireDeadlineBudget $budget, string $permission, bool $resolve, bool $attach): array
    {
        $db->scalar("SELECT pg_catalog.set_config('statement_timeout', ?, true)", [(string) $budget->statementTimeoutMs()], false);
        $access = new WorkspaceAccess($db, $actor);
        $inbox = self::isInbox($permission);
        if ($attach && (!$access->companyScope(self::ATTACH)
            || !$this->hasUnrestrictedGrant($db, $actor, self::SEND) || !$this->hasUnrestrictedGrant($db, $actor, self::ATTACH))) {
            throw new ContextDenied();
        }
        $read = $permission === self::FEED_READ ? self::FEED_READ : self::READ;
        if (!$inbox && (!$access->companyScope($read) || !$this->hasUnrestrictedGrant($db, $actor, $read)
            || ($permission !== $read && !$access->companyScope($permission)))) {
            throw new ContextDenied();
        }
        $row = $db->selectOne(<<<'SQL'
            SELECT s.id AS session_id, a.id AS assignment_id, f.org_scope_epoch, h.hierarchy_epoch,
                   r.code AS active_role_slug, e.payload_jcs, e.ed25519_sig, e.key_id
              FROM access.active_role_sessions s
              JOIN access.user_role_assignments a ON a.id = s.assignment_id
                  AND (a.company_id, a.principal_type, a.principal_id, a.role_id)
                      = (s.company_id, s.principal_type, s.principal_id, s.active_role_id)
              JOIN access.roles r ON r.id = s.active_role_id AND r.account_id = s.account_id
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
               AND EXISTS (
                   SELECT FROM access.role_permissions g
                    WHERE g.account_id = s.account_id AND g.role_id = r.id AND g.permission_key = ?
                      AND g.effect = 'allow'
                      AND (g.data_scope = 'company' OR (?::boolean AND g.data_scope = 'coassignee'))
                      AND (g.company_id IS NULL OR g.company_id = s.company_id)
                      AND g.abac_caveat IS NULL AND g.allowed_stage_ids IS NULL
                      AND COALESCE(g.condition_json, '{}') = '{}' AND COALESCE(g.stage_scope_json, '{}') = '{}'
                      AND g.field_policy_json IN ('{}', '{"default_mode":"read_write"}')
                      AND g.fls_overrides IN ('{}', '{"default_mode":"read_write"}')
               )
            SQL, [
                $actor->accountId(), $actor->companyId(), $actor->actorId(), $actor->sessionKey(), $actor->roleId(),
                $actor->roleRevision(), $actor->sessionEpoch(), $actor->accessEpoch(), $actor->orgEpoch(),
                $actor->policyEpoch(), $permission, $inbox,
            ], false);
        if ($row === null || !preg_match('/\A[a-z][a-z0-9_]{1,63}\z/', $row->active_role_slug)) {
            throw new ContextDenied();
        }

        $additional = $attach ? [self::ATTACH] : [];
        if ($resolve) {
            foreach (self::RESOLVE_GRANTS as $grant) {
                if ($access->companyScope($grant) && $this->hasUnrestrictedGrant($db, $actor, $grant)) {
                    $additional[] = $grant;
                }
            }
        }

        return [[
            'session_id' => $row->session_id, 'assignment_id' => $row->assignment_id,
            'role_revision' => $actor->roleRevision(), 'session_epoch' => $actor->sessionEpoch(),
            'access_epoch' => $actor->accessEpoch(), 'org_scope_epoch' => (int) $row->org_scope_epoch,
            'hierarchy_epoch' => (int) $row->hierarchy_epoch, 'policy_epoch' => $actor->policyEpoch(),
        ], $row, $additional];
    }
    private function hasUnrestrictedGrant(Connection $db, AccessProof $actor, string $permission): bool
    {
        return $db->scalar(<<<'SQL'
            SELECT EXISTS (
                SELECT FROM access.role_permissions g
                 WHERE g.account_id = ? AND g.role_id = ? AND g.permission_key = ?
                   AND g.effect = 'allow' AND g.data_scope = 'company'
                   AND (g.company_id IS NULL OR g.company_id = ?)
                   AND g.abac_caveat IS NULL AND g.allowed_stage_ids IS NULL
                   AND COALESCE(g.condition_json, '{}') = '{}' AND COALESCE(g.stage_scope_json, '{}') = '{}'
                   AND g.field_policy_json IN ('{}', '{"default_mode":"read_write"}')
                   AND g.fls_overrides IN ('{}', '{"default_mode":"read_write"}')
            )
            SQL, [$actor->accountId(), $actor->roleId(), $permission, $actor->companyId()], false) === true;
    }

    /** Returns the sole permission required by this exact browser operation. */
    private static function permission(string $method, string $path, string $peer = 'messenger'): ?string
    {
        if ($peer !== 'messenger') {
            return $peer === 'feed' && $method === 'GET' && $path === '/api/v1/feed/posts' ? self::FEED_READ : null;
        }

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
        if ($method === 'GET' && ($path === $comms.'/channels' || $path === '/api/v1/discussions/badges'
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

    private static function isInbox(string $permission): bool
    {
        return in_array($permission, [self::INBOX_VIEW, self::INBOX_MANAGE, self::PREFERENCES_MANAGE], true);
    }

    private static function isResolve(string $path): bool
    {
        return in_array($path, ['/api/v1/discussions/resolve', '/api/v1/comms/discussions/resolve'], true);
    }

}
