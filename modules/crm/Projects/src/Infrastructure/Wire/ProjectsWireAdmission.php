<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Infrastructure\Wire;

use App\Tenancy\OrgScopeExtensionDecoder;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use FlexCrm\Modules\Organization\Contracts\SignedSnapshotVerifier;
use FlexCrm\Modules\Projects\Application\Services\ProjectProvisioningOrchestrator;
use FlexCrm\Modules\Projects\Infrastructure\Repositories\ProjectWorkspaceRepository;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Data\Context\ExtensionRef;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Selection;
use Tenant\Data\Verification\BindingExpectation;
use Throwable;

final readonly class ProjectsWireAdmission
{
    public const string PATH = '/internal/v1/projects/read-write-scope';
    public const string OPERATION = 'projects.workspace.read_write_scope';
    public const string CLIENT = 'projects.wire_client';

    private const array ACTIONS = [
        'files' => ['project.drive.write', 'project.drive.read'],
        'messenger' => ['project.channel.send', 'project.channel.read', 'project.channel.edit', 'project.channel.delete', 'project.channel.react', 'project.channel.membership'],
        'feed' => ['project.feed.publish', 'project.feed.vote', 'project.feed.ack'],
    ];

    public function __construct(
        private WireProtocol $protocol,
        private WireClient $client,
        private Factory $cache,
        private ScopedDatabasePort $db,
        private SignedSnapshotVerifier $verifier,
    ) {}

    public function admit(Request $request): Selection
    {
        $raw = new WireRequest($request->getRealMethod(), $request->getRequestUri(), $request->headers->all(), $request->getContent());
        try {
            $this->client->refuseInsideTransaction();
            if (!$request->isSecure() || $request->method() !== 'POST' || $raw->method !== 'POST'
                || $raw->path !== self::PATH || strlen($raw->body) > 4096) {
                throw self::denied();
            }
            $call = $this->protocol->verifyRequest($raw, new WireOperation(self::OPERATION, 'POST', self::PATH, mutation: false));
            $ctx = $call->context;
            if ($ctx->audienceCell !== 'crm' || $ctx->scopeMode !== ScopeMode::Scoped || !$ctx->scopeId
                || !$ctx->activeRoleId || !$ctx->activeRoleSlug
                || !in_array($call->payload()->action ?? null, self::ACTIONS[$ctx->issuerCell] ?? [], true)) {
                throw self::denied();
            }
            $record = $this->cache->store('central')->get('tenant-route:v1:'.$ctx->accountId);
            if (($record['state'] ?? null) !== 'active' || ($record['resource_ref'] ?? null) !== 'account:'.$ctx->accountId
                || ($record['incarnation'] ?? null) !== $ctx->incarnation || !is_string($record['route_revision'] ?? null)) {
                throw self::denied();
            }
            $scope = new ExtensionRef(OrgScopeExtensionDecoder::TYPE, OrgScopeExtensionDecoder::VERSION, true, [
                'companyId' => $ctx->scopeId, 'companyMode' => $ctx->scopeMode->value,
                'activeRoleId' => $ctx->activeRoleId, 'activeRoleSlug' => $ctx->activeRoleSlug,
                'orgEpoch' => (string) $ctx->orgEpoch, 'actorId' => $ctx->actorId,
            ]);
            $request->attributes->set(WireCall::class, $call);

            return Selection::tenant(new IsolationIdentity('account', $ctx->accountId), new ProfileRef('laravel-pg-database', 1),
                [$scope], new BindingExpectation($record['resource_ref'], $ctx->incarnation, $record['route_revision']));
        } catch (Throwable $e) {
            $error = $e instanceof WireError ? $e : new WireError('project_authority_unavailable', 503, 'Project authority unavailable.', true);
            $result = $this->protocol->rejectRequest($raw, $error);
            throw new HttpResponseException(new Response($result->body, $result->status, $result->headers));
        }
    }

    /** Recheck the admitted assignment, grants, roster and signed entitlement before each network call. */
    public function outgoing(string $account, string $company, string $actor, string $cell, string $project, string $operation, ?object $lease): WireContext
    {
        $this->client->refuseInsideTransaction();
        if (!$lease) {
            throw self::denied();
        }
        $leaseQuery = fn () => $this->db->connection()->table('projects.outbox_events')->where([
            'id' => $lease->id, 'operation_id' => $lease->operation_id, 'payload_digest' => $lease->payload_digest,
            'lease_token' => $lease->lease_token, 'fencing_token' => $lease->fencing_token,
            'company_id' => $company, 'account_id' => $account, 'project_id' => $project, 'state' => 'leased',
        ])->whereRaw("payload_jcs->'children'->>? = ?", [$cell, $operation])
            ->whereRaw('lease_expires_at > clock_timestamp()');
        [$scope, $row, $payload] = $this->db->run(function () use ($account, $company, $actor, $cell, $project, $leaseQuery) {
            $scope = $this->db->scope();
            $db = $this->db->connection();
            $delegated = $db->scalar('SELECT current_user', [], false) === 'crm_core_worker';
            if ($scope->accountId !== $account || $scope->scopeId !== $company || (!$delegated && $scope->actorId !== $actor)
                || $scope->scopeMode !== ScopeMode::Scoped || !isset(self::ACTIONS[$cell])) {
                throw self::denied();
            }
            $event = $leaseQuery()->first();
            if (!$event) {
                throw self::denied();
            }
            $payload = json_decode($event->payload_jcs, true, flags: JSON_THROW_ON_ERROR);
            if ($payload['actor_id'] !== $actor || (!$delegated && $payload['active_role_id'] !== $scope->activeRoleId)
                || ($delegated && !isset($payload['session_id'], $payload['assignment_id'], $payload['active_role_id'],
                    $payload['role_revision'], $payload['policy_epoch'], $payload['session_epoch'], $payload['access_epoch'], $payload['org_epoch']))
                || !in_array($payload['permission'], ['tsk.project.manage', 'tasks.project.manage', 'projects.member.manage', 'projects.project.create'], true)) {
                throw self::denied();
            }
            $row = $db->selectOne(<<<'SQL'
                SELECT s.id, s.assignment_id, s.session_epoch, r.code, r.role_revision, f.access_epoch,
                       greatest(f.org_scope_epoch, h.hierarchy_epoch) AS org_epoch, e.policy_epoch,
                       e.payload_jcs, e.ed25519_sig, e.key_id
                FROM access.active_role_sessions s
                JOIN access.user_role_assignments a ON a.id = s.assignment_id AND a.principal_type = s.principal_type
                    AND a.principal_id = s.principal_id AND a.role_id = s.active_role_id AND a.company_id = s.company_id
                JOIN access.roles r ON r.id = s.active_role_id AND r.account_id = s.account_id AND r.role_revision = s.bound_role_revision
                JOIN access.epoch_fence f ON f.company_id = s.company_id AND f.principal_id = s.principal_id AND f.principal_type = s.principal_type
                JOIN org.tree_meta h ON h.id = 1
                JOIN org.entitlement_cache e ON e.id = 1 AND e.account_id = s.account_id
                JOIN projects.projects p ON p.company_id = s.company_id AND p.id = ? AND p.version = ? AND p.acl_epoch = ?
                JOIN access.role_permissions g ON g.account_id = s.account_id AND g.role_id = r.id AND g.permission_key = ?
                WHERE s.account_id = ? AND s.company_id = ? AND s.bound_company_id = s.company_id AND s.principal_type = 'user'
                  AND s.principal_id = ? AND s.active_role_id = ? AND s.invalidated_at IS NULL
                  AND (?::uuid IS NULL OR s.id = ?::uuid)
                  AND (s.expires_at IS NULL OR s.expires_at > clock_timestamp()) AND a.revoked_at IS NULL
                  AND (a.expires_at IS NULL OR a.expires_at > clock_timestamp()) AND e.expires_at > clock_timestamp()
                  AND r.azguard_panel = 'crm' AND NOT r.is_archived AND r.deleted_at IS NULL
                  AND (r.company_id IS NULL OR r.company_id = s.company_id)
                  AND g.effect = 'allow' AND g.data_scope = 'company' AND (g.company_id IS NULL OR g.company_id = s.company_id)
                  AND g.abac_caveat IS NULL AND g.allowed_stage_ids IS NULL
                  AND coalesce(g.condition_json, '{}') = '{}' AND coalesce(g.stage_scope_json, '{}') = '{}'
                ORDER BY s.id LIMIT 1
                SQL, [$project, $payload['version'], $payload['acl_epoch'], $payload['permission'], $account, $company,
                    $actor, $payload['active_role_id'], $payload['session_id'] ?? null, $payload['session_id'] ?? null], false);
            if (!$row) {
                throw self::denied();
            }
            foreach (['assignment_id', 'session_epoch', 'role_revision', 'policy_epoch', 'access_epoch', 'org_epoch'] as $name) {
                if (isset($payload[$name]) && $payload[$name] !== $row->{$name}) {
                    throw self::denied();
                }
            }
            $roster = $payload['member_user_ids'] ?? [$actor];
            ProjectWorkspaceRepository::assertRoster($db, $company, $roster);
            $members = $db->table('projects.project_members')->where(['company_id' => $company, 'project_id' => $project])
                ->where('project_role', '<>', 'external_guest')->pluck('id', 'user_id')->all();
            if (!isset($members[$actor]) || array_diff($roster, array_keys($members))
                || ($event->event_type === 'ensure_project_spaces' && ($payload['member_grants'] ?? null) != $members)) {
                throw self::denied();
            }

            return [$scope, $row, $payload];
        });
        $policy = $this->verifier->verify($account, $row->payload_jcs, $row->ed25519_sig, $row->key_id);
        $feature = $payload['permission'] === 'projects.project.create' ? 'projects.core.enabled' : 'tasks.processes.enabled';
        $slot = $policy->slots->{'base:plan'} ?? null;
        if ($policy->policy_epoch !== $row->policy_epoch || ($policy->features->{$feature} ?? null) !== true
            || !in_array($policy->account_billing_state, ['active', 'trial', 'grace_over_quota'], true)
            || !in_array($slot->state ?? '', ['active', 'grace'], true)
            || strtotime($policy->issued_at) > time() || strtotime($policy->expires_at) <= time()
            || (isset($slot->effective_from) && strtotime($slot->effective_from) > time())
            || (isset($slot->effective_until) && strtotime($slot->effective_until) <= time())) {
            throw self::denied();
        }

        // The signed entitlement recheck can outlive a claim. Re-read this exact generation before sending.
        if (!$this->db->run(fn () => $leaseQuery()->exists())) {
            throw self::denied();
        }

        return WireContext::fromClaims([
            'account_id' => $account, 'incarnation' => $scope->incarnation, 'company_id' => $company, 'company_mode' => 'scoped',
            'actor_id' => $actor, 'active_role_id' => $payload['active_role_id'], 'active_role_slug' => $row->code,
            'role_revision' => $row->role_revision, 'policy_epoch' => $row->policy_epoch,
            'access_epoch' => $row->access_epoch, 'org_epoch' => $row->org_epoch,
            'issuer_cell' => 'crm', 'audience_cell' => $cell, 'issued_at_unix_ms' => (int) (microtime(true) * 1000),
            'nonce' => bin2hex(random_bytes(16)), 'hop_count' => 0,
        ], $this->protocol->headers);
    }

    public function fence(object $event, array $payload, WireDeadlineBudget $budget): array
    {
        $receipts = [];
        foreach (array_keys(self::ACTIONS) as $cell) {
            $operation = $payload['children'][$cell];
            $ctx = $this->outgoing($event->account_id, $event->company_id, $payload['actor_id'], $cell, $event->project_id, $operation, $event);
            $body = ['projectId' => $event->project_id, 'resourceId' => $payload['resources'][$cell],
                'operationId' => $operation, 'nextEpoch' => $payload['next_epoch'], 'decision' => $payload['decision']];
            $reply = $this->client->call(new WireOperation($cell.'.projects.fence', 'POST', '/internal/v1/'.$cell.'/projects/fence'),
                $ctx, $operation, $operation, json_encode($body, JSON_THROW_ON_ERROR), $event->traceparent, budget: $budget);
            $data = $reply->result->data;
            if ($reply->result->outcome !== WireOutcome::Applied || $reply->result->status !== 200
                || ($data->operationId ?? null) !== $operation || ($data->projectId ?? null) !== $event->project_id
                || ($data->resourceId ?? null) !== $body['resourceId'] || ($data->appliedEpoch ?? null) !== $body['nextEpoch']) {
                throw ProjectProvisioningOrchestrator::incomplete($cell);
            }
            $receipts[$cell] = array_intersect_key((array) $data, array_flip(['projectId', 'resourceId', 'operationId', 'appliedEpoch']));
        }

        return $receipts;
    }

    private static function denied(): WireError
    {
        return new WireError('project_scope_denied', 403, 'The signed project operation is unavailable.');
    }
}
