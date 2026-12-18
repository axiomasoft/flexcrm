<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Presentation\Wire;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Infrastructure\Repositories\PgAccessAuthorityRepository;
use FlexCrm\Modules\Access\Infrastructure\Wire\CrmWireRoleProof;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\Projects\Application\Services\AclEpochDeltaPublisher;
use FlexCrm\Modules\Projects\Infrastructure\Repositories\ProjectWorkspaceRepository;
use FlexCrm\Modules\Projects\Infrastructure\Wire\ProjectsWireAdmission;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final readonly class ReadProjectWriteScopeHandler
{
    public function __construct(
        private ScopedDatabasePort $db,
        private PgAccessAuthorityRepository $authority,
        private AccessPipeline $access,
        private WireProtocol $wire,
        private AclEpochDeltaPublisher $versions,
    ) {}

    private function targetAllowed(Connection $db, string $company, string $project, string $target, ?string $role, string $actorRole): bool
    {
        $targetRole = $db->table('projects.project_members')->where(['company_id' => $company, 'project_id' => $project, 'user_id' => $target])
            ->lock('FOR SHARE NOWAIT')->value('project_role');
        if (!in_array($targetRole, ['project_member', 'project_moderator'], true)
            || ($actorRole === 'project_moderator' && $targetRole === 'project_moderator')) {
            return false;
        }
        ProjectWorkspaceRepository::assertRoster($db, $company, [$target]);
        return $role === null || ($role === 'moderator' ? $targetRole === 'project_moderator' : $targetRole === 'project_member');
    }

    private function channelGrant(Connection $db, AccessProof $proof, string $permission): bool
    {
        if (!$proof->allows('messenger.channel.read') || !$proof->allows($permission)) {
            return false;
        }
        foreach (['messenger.channel.read', $permission] as $key) {
            if (!$db->table('access.role_permissions')->where(['account_id' => $proof->accountId(), 'role_id' => $proof->roleId(),
                'permission_key' => $key, 'effect' => 'allow', 'data_scope' => 'company'])
                ->where(fn ($query) => $query->whereNull('company_id')->orWhere('company_id', $proof->companyId()))
                ->whereNull('abac_caveat')->whereNull('allowed_stage_ids')
                ->whereRaw("COALESCE(condition_json, '{}') = '{}' AND COALESCE(stage_scope_json, '{}') = '{}' AND field_policy_json IN ('{}', '{\"default_mode\":\"read_write\"}') AND fls_overrides IN ('{}', '{\"default_mode\":\"read_write\"}')")
                ->exists()) {
                return false;
            }
        }
        return true;
    }

    public function __invoke(Request $request): Response
    {
        $call = $request->attributes->get(WireCall::class);
        if (!$call instanceof WireCall || $call->operation->name !== ProjectsWireAdmission::OPERATION) {
            return new Response('', 403, ['Cache-Control' => 'no-store']);
        }
        try {
            $input = (array) $call->payload();
            if (array_diff(array_keys($input), ['projectId', 'action', 'resourceId', 'expectedEpoch', 'targetActorId', 'targetRole'])
                || !is_string($input['projectId'] ?? null) || !UuidV7::isValid($input['projectId'])
                || !is_string($input['resourceId'] ?? null)
                || !preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[457][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $input['resourceId'])
                || (array_key_exists('expectedEpoch', $input) && (!is_int($input['expectedEpoch']) || $input['expectedEpoch'] < 1))) {
                throw new WireError('invalid_project_scope', 422, 'Invalid project scope.');
            }
            $membership = ($input['action'] ?? null) === 'project.channel.membership';
            if ($membership ? (!is_string($input['targetActorId'] ?? null) || !preg_match('/\A[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $input['targetActorId'])
                || !array_key_exists('targetRole', $input) || !in_array($input['targetRole'], [null, 'participant', 'moderator'], true))
                : (array_key_exists('targetActorId', $input) || array_key_exists('targetRole', $input))) {
                throw new WireError('invalid_project_scope', 422, 'Invalid project scope.');
            }
            $proof = $this->db->run(fn () => CrmWireRoleProof::resolve($this->db->connection(), $this->authority, $call));
            $request->attributes->set(AccessProof::REQUEST_ATTRIBUTE, $proof);
            $grant = $this->access->prepare('projects.project.view', ['id'], feature: 'tasks.processes.enabled',
                resource: ['company_id' => $proof->companyId(), 'id' => $input['projectId']]);
            $result = $this->access->execute($grant, function (Connection $db) use ($grant, $call, $input, $proof) {
                if ($grant->staleEntitlements || $grant->accountId !== $proof->accountId() || $grant->companyId !== $proof->companyId()
                    || $grant->activeRoleId !== $proof->roleId() || $grant->actorId !== $proof->actorId()
                    || $grant->policyEpoch !== $proof->policyEpoch() || $grant->roleRevision !== $proof->roleRevision()
                    || $grant->accessEpoch !== $proof->accessEpoch() || !$call->deadline->remainingMs()) {
                    throw new WireError('project_scope_denied', 403, 'The signed project authority changed.');
                }
                [$resource, $switch] = match ($call->context->issuerCell) {
                    'messenger' => ['chat_space_id', 'chat'],
                    'files' => ['drive_id', 'drive'],
                    'feed' => ['feed_group_id', 'feed'],
                };
                $row = $db->table('projects.projects as p')->join('projects.project_members as m', 'p.id', '=', 'm.project_id')
                    ->where(['p.company_id' => $proof->companyId(), 'm.company_id' => $proof->companyId(), 'm.user_id' => $proof->actorId(),
                        'p.id' => $input['projectId'], 'p.provisioning_state' => 'ready', 'p.'.$resource => $input['resourceId']])
                    ->where('m.project_role', '<>', 'external_guest')->lock('FOR SHARE OF p NOWAIT')
                    ->first(['m.id as membership_id', 'm.project_role', 'p.id', 'p.status', 'p.acl_epoch', 'p.version', 'p.features', 'p.provisioning_state',
                        'p.drive_id', 'p.chat_space_id', 'p.feed_group_id']);
                if (!$row || !ProjectWorkspaceRepository::provisioned($db, $proof->companyId(), $row,
                    $call->context->issuerCell === 'files' ? null : $proof->actorId())) {
                    throw new WireError('project_not_found', 404, 'Project not found.');
                }
                if (($input['expectedEpoch'] ?? $row->acl_epoch) !== $row->acl_epoch) {
                    throw new WireError('project_epoch_changed', 409, 'Project permission changed.');
                }
                ProjectWorkspaceRepository::assertRoster($db, $proof->companyId(), [$proof->actorId()]);
                $enabled = (json_decode($row->features, true, flags: JSON_THROW_ON_ERROR)[$switch] ?? true)
                    && !ProjectWorkspaceRepository::pending($db, $proof->companyId(), $row->id);

                $versions = ['aclEpoch' => $row->acl_epoch, 'projectVersion' => $row->version];
                if (in_array($input['action'], ['project.drive.read', 'project.channel.read'], true)) {
                    // Local ACL is checked independently by each resource owner. A read grants no mutation.
                    $allowed = match ($input['action']) {
                        'project.drive.read' => $call->context->issuerCell === 'files' && $row->status === 'active',
                        'project.channel.read' => $call->context->issuerCell === 'messenger' && in_array($row->status, ['active', 'archived'], true),
                    };
                    $readable = $enabled && $allowed && $proof->allows('projects.project.view');

                    return WireResult::applied((object) (['readable' => $readable] + $versions));
                }

                $allowed = match ($input['action']) {
                    'project.channel.edit' => $this->channelGrant($db, $proof, 'messenger.message.edit'),
                    'project.channel.delete' => $this->channelGrant($db, $proof, 'messenger.message.delete'),
                    'project.channel.react' => $this->channelGrant($db, $proof, 'messenger.message.react'),
                    'project.channel.membership' => $this->channelGrant($db, $proof, 'messenger.channel.membership')
                        && in_array($row->project_role, ['project_owner', 'project_moderator'], true)
                        && $this->targetAllowed($db, $proof->companyId(), $row->id, $input['targetActorId'], $input['targetRole'], $row->project_role),
                    default => true,
                };
                return WireResult::applied((object) (['writable' => $enabled && $row->status === 'active' && $allowed] + $versions));
            });
            if (!$this->versions->currentVersions($proof->accountId(), $proof->companyId(), $input['projectId'],
                $result->data->aclEpoch, $result->data->projectVersion)) {
                throw new WireError('project_epoch_changed', 409, 'Project permission changed.');
            }
        } catch (Throwable $e) {
            $error = match (true) {
                $e instanceof WireError => $e,
                $e instanceof DomainProblem && $e->httpStatus() < 500 => new WireError('project_scope_denied', 403, 'Project access denied.'),
                default => new WireError('project_authority_unavailable', 503, 'Project authority unavailable.', true),
            };
            $result = $this->wire->failure($error, $call->traceparent);
        } finally {
            $request->attributes->remove(AccessProof::REQUEST_ATTRIBUTE);
        }
        $reply = $this->wire->response($call, $result);

        return new Response($reply->body, $reply->status, $reply->headers + ['Cache-Control' => 'no-store']);
    }
}
