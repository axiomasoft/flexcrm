<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Infrastructure\Repositories;

use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Projects\Application\Dtos\CreatedProjectOutput;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectMemberRepository;
use FlexCrm\Modules\Projects\Domain\Entities\Project;
use FlexCrm\Modules\Projects\Domain\Entities\ProjectMember;
use FlexCrm\Modules\Projects\Domain\ValueObjects\DeterministicSpaceIds;
use FlexCrm\Modules\Projects\Domain\ValueObjects\ProjectPrincipalUrn;
use FlexCrm\Modules\Projects\Infrastructure\Persistence\PgProjectRepository;
use FlexCrm\Modules\Tasks\Application\Actions\ProjectProjectionAction;
use FlexCrm\Modules\Tasks\Application\Dtos\ProjectProjectionInput;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;

final readonly class ProjectWorkspaceRepository
{
    private const array LEGACY = ['description', 'department_id', 'group_id', 'default_task_type_id', 'auto_schedule_dag'];

    public function __construct(
        private PgProjectRepository $projects,
        private ProjectMemberRepository $members,
        private ProjectProjectionAction $tasks,
        private JcsCanonicalizer $jcs,
        private StateMachineSqlGuard $stateGuard,
    ) {}

    private function intent(Connection $db, OperationContext $ctx, PreparedAuthorization $grant, array $command): array
    {
        $key = $ctx->idempotencyKey;
        if (!$key || !$db->scalar('SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))',
            ['projects:'.$grant->companyId.':'.$key], false)) {
            throw self::conflict('command_busy');
        }
        $digest = hash('sha256', $this->jcs->canonicalizeValue([$grant->actorId, $grant->activeRoleId, $command], true));
        $existing = $db->table('projects.outbox_events')->where([
            'account_id' => $grant->accountId, 'company_id' => $grant->companyId, 'idempotency_key' => $key,
        ])->lock('FOR UPDATE NOWAIT')->first();
        if ($existing) {
            $saved = json_decode($existing->payload_jcs, true, flags: JSON_THROW_ON_ERROR);
            if (($saved['request_digest'] ?? null) !== $digest) {
                throw self::conflict('idempotency_conflict');
            }

            return [$existing, $saved];
        }

        return [null, [
            'request_digest' => $digest, 'actor_id' => $grant->actorId, 'active_role_id' => $grant->activeRoleId,
            'session_id' => $grant->sessionId, 'permission' => $grant->permission,
            'assignment_id' => $grant->assignmentId, 'session_epoch' => $grant->sessionEpoch,
            'role_revision' => $grant->roleRevision, 'access_epoch' => $grant->accessEpoch,
            'policy_epoch' => $grant->policyEpoch, 'org_epoch' => max($grant->hierarchyEpoch, $grant->orgScopeEpoch),
        ]];
    }

    public function create(Connection $db, OperationContext $ctx, PreparedAuthorization $grant, array $fields): CreatedProjectOutput
    {
        [$existing, $payload] = $this->intent($db, $ctx, $grant, ['create', $fields]);
        if ($existing) {
            $this->requireProject($db, $grant->companyId, $existing->project_id);

            return new CreatedProjectOutput($existing->project_id, $existing->operation_id, 'provisioning', 1);
        }
        if (getenv('FLEXCRM_PROJECT_CREATION') === 'off') {
            throw new DomainProblem(ProblemCategory::Unavailable, 'projects.creation_disabled', 'Project creation is disabled.');
        }
        $id = UuidV7::generate();
        $company = $grant->companyId;
        $owner = $fields['owner_id'] ?? $grant->actorId;
        $people = [$owner => 'project_owner'];
        if ($grant->actorId !== $owner) {
            $people[$grant->actorId] = 'project_member';
        }
        foreach ($fields['memberRefs'] as $member) {
            if ($member['userId'] === $owner || $member['userId'] === $grant->actorId) {
                throw self::conflict('invalid_owner');
            }
            $people[$member['userId']] = $member['role'];
        }
        self::assertRoster($db, $company, array_keys($people));
        $spaces = DeterministicSpaceIds::forProject($grant->accountId, $id, $company);
        $custom = array_intersect_key($fields, array_flip([...self::LEGACY, 'goal', 'startsOn', 'endsOn', 'tags', 'guestScope']));
        $project = new Project($id, $company, $fields['code'], trim($fields['name']), 'project', $fields['visibility'],
            $fields['status'] ?? 'active', $spaces->driveId, $spaces->chatSpaceId, $spaces->feedGroupId, 'provisioning',
            1, 1, $owner, $fields['switches'] + ['tasks' => true, 'drive' => true, 'chat' => true, 'feed' => true], customFields: $custom);
        $member = static fn (string $user, string $role) => new ProjectMember(UuidV7::generate(), $id, $company, $user, $role,
            $role === 'external_guest' ? 'assigned_or_followed_only' : 'project_wide');
        $grants = [];
        foreach ($people as $user => $role) {
            $grants[$user] = $member($user, $role);
        }
        $saved = $this->projects->createWithOutbox($project, $grants[$owner], $grant->accountId,
            $ctx->operationId->value, $ctx->idempotencyKey, $payload + [
                'project_id' => $id, 'owner_user_id' => $owner, 'version' => 1, 'acl_epoch' => 1,
                'member_user_ids' => array_keys(array_diff($people, ['external_guest'])),
                'member_grants' => array_map(static fn (ProjectMember $m) => $m->id,
                    array_filter($grants, static fn (ProjectMember $m) => !$m->isExternalGuest())),
                'title' => $project->title, 'status' => $project->status, 'projection' => $custom,
            ], $ctx->traceparent);
        foreach ($people as $user => $role) {
            if ($user !== $owner) {
                $this->members->upsertMember($grants[$user]);
            }
        }
        $this->tasks->execute(new ProjectProjectionInput($company, $id, [
            'code' => $saved->code, 'name' => $saved->title, 'owner_id' => $owner, 'status' => $saved->status,
        ] + $custom));

        return new CreatedProjectOutput($id, $ctx->operationId->value, $saved->provisioningState, $saved->version);
    }

    public static function assertRoster(Connection $db, string $company, array $ids): void
    {
        $active = $db->table('org.org_company_members as m')->join('org.org_users as u', 'u.id', '=', 'm.user_id')
            ->where('m.company_id', $company)->whereNull('m.deleted_at')->whereNull('u.deleted_at')
            ->where('u.status', 'active')->where('u.seat_state', '<>', 'deactivated')
            ->whereIn('m.user_id', $ids)->orderBy('m.user_id')->lock('FOR SHARE OF m NOWAIT')->pluck('m.user_id')->all();
        if (!$ids || array_diff($ids, $active)) {
            throw new DomainProblem(ProblemCategory::Authorization, 'projects.invalid_roster', 'Project member is unavailable.');
        }
    }

    private static function visible(Connection $db, string $company, string $actor): Builder
    {
        return $db->table('projects.projects as p')->where('p.company_id', $company)
            ->whereNotExists(static fn (Builder $q) => $q->from('projects.project_members as guest')
                ->whereColumn('guest.project_id', 'p.id')->whereColumn('guest.company_id', 'p.company_id')
                ->where('guest.user_id', $actor)->where('guest.project_role', 'external_guest'))
            ->where(static fn (Builder $q) => $q->where('p.owner_user_id', $actor)
                ->orWhereIn('p.visibility', ['internal_company', 'public_portal'])
                ->orWhereExists(static fn (Builder $m) => $m->from('projects.project_members as pm')
                    ->whereColumn('pm.project_id', 'p.id')->whereColumn('pm.company_id', 'p.company_id')
                    ->where('pm.user_id', $actor)->where('pm.project_role', '<>', 'external_guest')));
    }

    public function workspace(Connection $db, PreparedAuthorization $grant, ?string $id, ?string $after): array
    {
        $company = $grant->companyId;
        $rows = self::visible($db, $company, $grant->actorId)
            ->when($id !== null, fn ($q) => $q->where('p.id', $id))
            ->when($after !== null, fn ($q) => $q->where('p.id', '>', $after))
            ->orderBy('p.id')->limit(100)->get()->keyBy('id');
        if ($rows->isEmpty()) {
            return [];
        }
        $ids = $rows->keys()->all();
        $projection = $this->tasks->read($company, $ids);
        $events = $db->table('projects.outbox_events')->where('company_id', $company)->whereIn('project_id', $ids)
            ->whereIn('event_type', ['ensure_project_spaces', 'project_write_fence'])
            ->orderByDesc('created_at')->get()->groupBy('project_id');
        $members = $db->table('projects.project_members')->where('company_id', $company)
            ->whereIn('project_id', $ids)->orderBy('user_id')->get()->groupBy('project_id');
        $result = [];
        foreach ($rows as $row) {
            $journal = $events->get($row->id, collect());
            $ensure = $journal->firstWhere('event_type', 'ensure_project_spaces');
            $pending = $journal->contains(fn ($e) => $e->event_type === 'project_write_fence' && $e->state !== 'published');
            $task = $projection[$row->id] ?? null;
            if (!$task && $ensure && $row->owner_user_id === $grant->actorId && !$pending) {
                $locked = $this->requireProject($db, $company, $row->id);
                if ($locked->version === $row->version && preg_match('/\A[A-Z0-9_-]{2,16}\z/', $row->code)) {
                    $this->project($locked);
                    $task = $this->tasks->read($company, [$row->id])[$row->id] ?? null;
                }
            }
            if (!$task || $task->id !== $row->id) {
                if ($id !== null) {
                    throw self::conflict('projection_missing');
                }

                continue;
            }
            $payload = $ensure ? json_decode($ensure->payload_jcs, true, flags: JSON_THROW_ON_ERROR) : [];
            $receipts = $payload['receipts'] ?? [];
            $ready = $row->provisioning_state === 'ready' && $ensure?->state === 'published'
                && ($receipts['drive']['drive_id'] ?? null) === $row->drive_id
                && ($receipts['chat']['space_id'] ?? null) === $row->chat_space_id
                && ($receipts['feed']['group_id'] ?? null) === $row->feed_group_id;
            $state = $ready ? 'ready' : ($ensure?->state === 'pending' || $ensure?->state === 'leased' ? 'provisioning' : 'degraded');
            $features = json_decode($row->features, true, flags: JSON_THROW_ON_ERROR);
            $roster = $members->get($row->id, collect());
            $membership = $roster->firstWhere('user_id', $grant->actorId);
            $member = $membership !== null;
            // A rejoin creates a new grant. The previous roster receipt cannot authorize that grant.
            $confirmed = $member && ($payload['member_grants'][$grant->actorId] ?? null) === $membership->id;
            $capabilities = [];
            $details = [];
            if ($row->status === 'active' && !$pending) {
                if ($row->owner_user_id === $grant->actorId) {
                    $capabilities[] = 'manage';
                    if ($ready) {
                        $capabilities[] = 'members';
                    }
                } elseif (!$member && $ready && $row->visibility !== 'private') {
                    $capabilities[] = 'join';
                }
            }
            if ($member && ($features['tasks'] ?? true)) {
                $capabilities[] = 'tasks';
            }
            foreach (['chat' => 'chat_space_id', 'drive' => 'drive_id', 'feed' => 'feed_group_id'] as $space => $column) {
                if ($space !== 'drive' && !$confirmed) {
                    continue;
                }
                if ($member && ($row->status === 'active' || ($space === 'chat' && $row->status === 'archived')) && $ready && !$pending && ($features[$space] ?? true)) {
                    $capabilities[] = $space === 'drive' ? 'files' : $space;
                    $details[$column] = $row->{$column};
                }
            }
            if ($member) {
                $details['memberRefs'] = $roster->map(fn ($m) => ['userId' => $m->user_id, 'role' => $m->project_role])->values()->all();
            }
            $custom = json_decode($row->custom_fields, true, flags: JSON_THROW_ON_ERROR);
            $resources = array_fill_keys(['drive', 'chat', 'feed'], $state);
            if ($ready && $member && !$confirmed) {
                $resources['chat'] = $resources['feed'] = 'provisioning';
            }
            $result[] = [
                'id' => $row->id, 'company_id' => $company, 'code' => $row->code, 'name' => $row->title, 'owner_id' => $row->owner_user_id,
                'visibility' => $row->visibility, 'status' => $row->status, 'version' => $row->version,
                'acl_epoch' => $row->acl_epoch, 'provisioning_state' => $state, 'fence_pending' => $pending,
                'resources' => $resources,
                'switches' => array_intersect_key($features, array_flip(['drive', 'chat', 'tasks', 'feed', 'notifications']))
                    + ['drive' => true, 'chat' => true, 'tasks' => true, 'feed' => true],
                'capabilities' => $capabilities, 'operation_id' => $ensure?->operation_id,
            ] + $details + array_intersect_key($custom, array_flip(['goal', 'startsOn', 'endsOn', 'tags', 'guestScope'])) + (array) $task;
        }

        return $result;
    }

    private function requireProject(Connection $db, string $company, string $id): object
    {
        return $db->table('projects.projects')->where(['company_id' => $company, 'id' => $id])
            ->lock('FOR UPDATE NOWAIT')->first()
            ?? throw new DomainProblem(ProblemCategory::NotFound, 'projects.project_not_found', 'Project not found.');
    }

    private function project(object $row): void
    {
        $custom = json_decode($row->custom_fields, true, flags: JSON_THROW_ON_ERROR);
        $this->tasks->execute(new ProjectProjectionInput($row->company_id, $row->id, [
            'code' => $row->code, 'name' => $row->title, 'owner_id' => $row->owner_user_id,
            'status' => $row->status === 'active' ? 'active' : 'archived',
        ] + array_intersect_key($custom, array_flip(self::LEGACY))));
    }

    public function deliveryId(Connection $db, PreparedAuthorization $grant, string $project, string $operation): ?string
    {
        return $db->table('projects.outbox_events')->where([
            'account_id' => $grant->accountId, 'company_id' => $grant->companyId, 'project_id' => $project,
            'operation_id' => $operation, 'event_type' => 'ensure_project_spaces',
        ])->whereIn('state', ['pending', 'uncertain'])->value('id');
    }

    public static function provisioned(Connection $db, string $company, object $project, ?string $actor = null): bool
    {
        return $project->provisioning_state === 'ready' && $db->table('projects.outbox_events')->where([
            'company_id' => $company, 'project_id' => $project->id,
            'event_type' => 'ensure_project_spaces', 'state' => 'published',
        ])->whereRaw("payload_jcs #>> '{receipts,drive,drive_id}' = ?", [$project->drive_id])
            ->whereRaw("payload_jcs #>> '{receipts,chat,space_id}' = ?", [$project->chat_space_id])
            ->whereRaw("payload_jcs #>> '{receipts,feed,group_id}' = ?", [$project->feed_group_id])
            ->when($actor !== null, static fn (Builder $q) =>
                $q->whereRaw("payload_jcs->'member_grants'->>? = ?", [$actor, $project->membership_id]))
            ->exists();
    }

    public static function pending(Connection $db, string $company, string $id): bool
    {
        return $db->table('projects.outbox_events')->where([
            'company_id' => $company, 'project_id' => $id, 'event_type' => 'project_write_fence',
        ])->where('state', '<>', 'published')->exists();
    }

    public static function assertTaskWrite(Connection $db, string $company, string $actor, string $id): void
    {
        $project = self::visible($db, $company, $actor)->where('p.id', $id)->where('p.status', 'active')
            ->lock('FOR UPDATE OF p NOWAIT')->first();
        if (!$project || self::pending($db, $company, $id)
            || !$db->table('projects.outbox_events')->where([
                'company_id' => $company, 'project_id' => $id, 'event_type' => 'ensure_project_spaces',
            ])->whereRaw("payload_jcs->>'project_id' = ?", [$id])->exists()
            || !(json_decode($project->features, true, flags: JSON_THROW_ON_ERROR)['tasks'] ?? true)
            || !$db->table('projects.project_members')->where(['company_id' => $company, 'project_id' => $id, 'user_id' => $actor])
                ->where('project_role', '<>', 'external_guest')->exists()) {
            throw new DomainProblem(ProblemCategory::Authorization, 'projects.write_denied', 'The project is not writable.');
        }
    }

    public function change(Connection $db, OperationContext $ctx, PreparedAuthorization $grant, string $id, string $kind, array $fields, ?int $expected): array
    {
        [$existing, $payload] = $this->intent($db, $ctx, $grant, [$kind, $id, $fields, $expected]);
        if ($existing) {
            return $existing->event_type === 'project_write_fence' && $existing->state !== 'published'
                ? ['pending_id' => $existing->id, 'response' => $payload['response']]
                : ['response' => $payload['response']];
        }
        $company = $grant->companyId;
        $project = $this->requireProject($db, $company, $id);
        if ($kind === 'legacy_membership') {
            // The N-1 membership command has no version field. Snapshot under its owner lock.
            $kind = 'membership';
            $expected = $project->version;
        }
        $join = $kind === 'membership' && $fields['action'] === 'join' && $fields['user_id'] === $grant->actorId
            && $project->visibility !== 'private' && $fields['role'] === 'project_member';
        if ($project->owner_user_id !== $grant->actorId && !$join) {
            throw new DomainProblem(ProblemCategory::Authorization, 'projects.owner_required', 'The project owner is required.');
        }
        if ($project->status !== 'active' || self::pending($db, $company, $id)
            || ($expected !== null && $expected !== $project->version)
            || ($expected === null && ($kind === 'membership' || isset($fields['visibility']) || isset($fields['retry_operation_id']) || ($fields['status'] ?? '') === 'archived'))) {
            throw self::conflict('version_conflict_or_locked');
        }
        $event = 'projects.workspace.changed.v1';
        $response = [];
        $payload += ['project_id' => $id, 'kind' => $kind, 'version' => $project->version,
            'acl_epoch' => $project->acl_epoch, 'fields' => $fields, 'status' => $project->status];
        if (isset($fields['retry_operation_id'])) {
            $updated = $db->table('projects.outbox_events')->where([
                'company_id' => $company, 'project_id' => $id, 'event_type' => 'ensure_project_spaces',
                'operation_id' => $fields['retry_operation_id'], 'ordering_seq' => $project->version,
            ])->whereIn('state', ['uncertain', 'pending'])->update([
                'available_at' => $db->raw('clock_timestamp()'), 'attempts' => 0,
            ]);
            if ($updated !== 1) {
                throw self::conflict('operation_mismatch');
            }
            $event = 'projects.provisioning.retry';
        } else {
            if (!self::provisioned($db, $company, $project)) {
                throw self::conflict('provisioning_pending');
            }
            $decision = match (true) {
                $kind === 'delete', ($fields['status'] ?? '') === 'archived' => 'archive',
                isset($fields['visibility']) && $fields['visibility'] !== $project->visibility => 'restrict',
                default => null,
            };
            if ($kind === 'membership') {
                if ($fields['user_id'] === $project->owner_user_id) {
                    throw self::conflict('invalid_owner');
                }
                $current = $this->members->findMember($id, $fields['user_id']);
                if ($fields['action'] !== 'remove') {
                    self::assertRoster($db, $company, [$fields['user_id']]);
                }
                if ($fields['action'] === 'remove' || $current) {
                    $decision = 'revoke';
                }
                if (($fields['action'] === 'remove' && !$current) || ($current && in_array($fields['action'], ['add', 'join'], true))) {
                    throw self::conflict('membership_changed');
                }
                $response = $fields + ['version' => $project->version + 1, 'acl_epoch' => $project->acl_epoch + 1];
            } elseif (array_key_exists('owner_id', $fields) && $fields['owner_id'] !== $project->owner_user_id) {
                throw self::conflict('invalid_owner');
            }
            if ($decision !== null) {
                if ($kind === 'delete') {
                    $this->tasks->assertDeletable($company, $id);
                } elseif ($kind === 'update' && array_diff(array_keys($fields), ['visibility', 'status'])) {
                    // A remote archive cannot be undone if a unique code or a new FK fails in TX2.
                    throw self::conflict('separate_restriction_required');
                }
                $event = 'project_write_fence';
                $payload += [
                    'resources' => ['files' => $project->drive_id, 'messenger' => $project->chat_space_id, 'feed' => $project->feed_group_id],
                    'children' => ['files' => UuidV7::generate(), 'messenger' => UuidV7::generate(), 'feed' => UuidV7::generate()],
                    'decision' => $decision, 'next_epoch' => $project->acl_epoch + 1,
                ];
            } else {
                $this->applyChange($db, $project, $payload);
                $payload['version']++;
                if ($kind === 'membership') {
                    $payload['acl_epoch']++;
                }
            }
        }
        $this->projects->insertOutboxRow($db, $grant->accountId, $company, $id, $event,
            $ctx->operationId->value, $ctx->idempotencyKey, $payload['version'], $payload + ['response' => $response], $ctx->traceparent);
        if ($event === 'project_write_fence') {
            return ['pending_id' => $db->table('projects.outbox_events')->where('company_id', $company)
                ->where('idempotency_key', $ctx->idempotencyKey)->value('id'), 'response' => $response];
        }

        return ['response' => $response];
    }

    /** Called under both the event lease and project locks in worker TX2. */
    public function finishFence(Connection $db, object $event, array $payload): void
    {
        $project = $this->requireProject($db, $event->company_id, $event->project_id);
        if ($project->version !== $payload['version'] || $project->acl_epoch !== $payload['acl_epoch']
            || $project->status !== 'active' || $project->provisioning_state !== 'ready'
            || $project->owner_user_id !== $payload['actor_id']
            || $payload['resources'] != ['files' => $project->drive_id, 'messenger' => $project->chat_space_id, 'feed' => $project->feed_group_id]) {
            throw self::conflict('stale_fence');
        }
        $this->applyChange($db, $project, $payload);
        $this->projects->insertOutboxRow($db, $event->account_id, $event->company_id, $event->project_id,
            'projects.workspace.changed.v1', $event->operation_id, 'event:'.$event->id, $project->version + 1, [
                'project_id' => $event->project_id, 'acl_epoch' => $payload['next_epoch'],
                'decision' => $payload['decision'], 'version' => $project->version + 1, 'actor_id' => $payload['actor_id'],
            ], $event->traceparent);
    }

    private function applyChange(Connection $db, object $project, array $payload): void
    {
        $fields = $payload['fields'];
        $id = $project->id;
        $company = $project->company_id;
        $record = $db->table('projects.projects')->where(['id' => $id, 'company_id' => $company, 'version' => $project->version]);
        if ($payload['kind'] === 'delete') {
            $this->tasks->execute(new ProjectProjectionInput($company, $id, [], true));
            if ($record->delete() !== 1) {
                throw self::conflict('stale_fence');
            }

            return;
        }
        $update = ['version' => $project->version + 1, 'updated_at' => $db->raw('clock_timestamp()')];
        if (isset($payload['decision']) || $payload['kind'] === 'membership') {
            $update['acl_epoch'] = $project->acl_epoch + 1;
        }
        if ($payload['kind'] === 'membership') {
            if ($fields['action'] === 'remove') {
                if (!$this->members->removeMember($id, $fields['user_id'])) {
                    throw self::conflict('membership_changed');
                }
            } else {
                $role = ProjectPrincipalUrn::normalizeToDatabaseRole($fields['role']);
                self::assertRoster($db, $company, [$fields['user_id']]);
                if (($payload['decision'] ?? null) === 'revoke' && !$this->members->removeMember($id, $fields['user_id'])) {
                    throw self::conflict('membership_changed');
                }
                $this->members->upsertMember(new ProjectMember(UuidV7::generate(), $id, $company, $fields['user_id'],
                    $role, $role === 'external_guest' ? 'assigned_or_followed_only' : 'project_wide'));
            }
        } else {
            $update += array_intersect_key($fields, array_flip(['code', 'status', 'visibility']));
            if (isset($fields['name'])) {
                $update['title'] = trim($fields['name']);
            }
            $custom = array_intersect_key($fields, array_flip(self::LEGACY)) + json_decode($project->custom_fields, true, flags: JSON_THROW_ON_ERROR);
            $update['custom_fields'] = json_encode((object) $custom, JSON_THROW_ON_ERROR);
        }
        if ($this->stateGuard->runGuarded('projects.project', ['projects.projects'], fn () => $record->update($update), $db) !== 1) {
            throw self::conflict('stale_fence');
        }
        $this->project($this->requireProject($db, $company, $id));
    }

    private static function conflict(string $code): DomainProblem
    {
        return new DomainProblem(ProblemCategory::Conflict, 'projects.'.$code, 'The project command conflicts with its current state.');
    }
}
