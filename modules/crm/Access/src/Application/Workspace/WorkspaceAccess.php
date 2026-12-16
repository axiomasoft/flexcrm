<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Workspace;

use FlexCrm\Modules\Access\Infrastructure\AzGuard\OrgScopeResourceMatcher;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;

final readonly class WorkspaceAccess
{
    public function __construct(private Connection $db, private AccessProof $actor) {}

    private function assignments(): Builder
    {
        return $this->db->table('access.user_role_assignments as a')
            ->join('access.roles as r', 'a.role_id', '=', 'r.id')
            ->where('a.company_id', $this->actor->companyId())->where('a.principal_type', 'user')
            ->where(fn ($q) => $q->whereNull('r.company_id')->orWhere('r.company_id', $this->actor->companyId()))
            ->whereNull('a.revoked_at')->whereRaw('(a.expires_at IS NULL OR a.expires_at > clock_timestamp())')
            ->where('r.azguard_panel', 'crm')->whereNull('r.deleted_at')->where('r.is_archived', false);
    }

    public function companyScope(string $permission): bool
    {
        if (! $this->actor->allows($permission)) {
            return false;
        }
        $grant = $this->db->table('access.role_permissions')->where('role_id', $this->actor->roleId())
            ->where('permission_key', $permission)->where('effect', 'allow')
            ->first(['data_scope', 'condition_json', 'stage_scope_json']);

        return $grant && OrgScopeResourceMatcher::allows(
            ['company_id' => $this->actor->companyId(), 'actor_id' => $this->actor->actorId()], [],
            ['data_scope' => $grant->data_scope, 'condition' => json_decode($grant->condition_json ?? '[]', true, flags: JSON_THROW_ON_ERROR),
                'stage_scope' => json_decode($grant->stage_scope_json ?? '[]', true, flags: JSON_THROW_ON_ERROR)], $permission, null);
    }

    /** Extra assignments only narrow or extend this actor's active role in the current company. */
    public function rights(): array
    {
        $current = $this->assignments()->where('a.principal_id', $this->actor->actorId())
            ->where('a.role_id', $this->actor->roleId())->first(['a.meta', 'r.code']);
        abort_if(! $current || $current->code === 'external_collaborator', 403);
        $meta = json_decode($current->meta, true, flags: JSON_THROW_ON_ERROR);
        $denied = $this->db->table('access.role_permissions')->where('role_id', $this->actor->roleId())
            ->where('effect', 'deny')->pluck('permission_key')->all();
        $allowed = static fn (string $key): bool => ! in_array($key, $denied, true);

        return [
            'all_projects' => $allowed('projects.project.view') && ($this->companyScope('projects.project.view') || ($meta['all_projects'] ?? false) === true),
            'task_submit' => $allowed('tasks.task.submit') && $this->actor->allows('tasks.task.view') && ($this->actor->allows('tasks.task.submit') || ($meta['task_submit'] ?? false) === true),
            'chat_write' => $allowed('messenger.message.post_internal') && $this->actor->allows('messenger.chats.read') && ($this->actor->allows('messenger.message.post_internal') || ($meta['chat_write'] ?? false) === true),
            'disk_write' => $allowed('files.objects.write') && $this->actor->allows('files.objects.read') && ($this->actor->allows('files.objects.write') || $this->actor->allows('org.companies.manage') || ($meta['disk_write'] ?? false) === true),
        ];
    }

    public function directory(): array
    {
        if (! $this->actor->allows('access.assignments.manage')) {
            return ['assignments' => [], 'roles' => []];
        }
        $assignments = $this->assignments()->select(['a.id', 'a.principal_id as user_id', 'r.id as role_id', 'r.name', 'r.code', 'a.is_default'])
            ->selectRaw("coalesce(a.meta->>'all_projects', 'false') = 'true' as all_projects,
            coalesce(a.meta->>'chat_write','false') = 'true' as chat_write,
            coalesce(a.meta->>'task_submit','false') = 'true' as task_submit,
            coalesce(a.meta->>'disk_write','false') = 'true' as disk_write")->get();
        $roles = $this->db->table('access.roles')->whereNull('deleted_at')->where('is_archived', false)
            ->where('azguard_panel', 'crm')->whereIn('code', ['department_head', 'employee'])
            ->where(fn ($q) => $q->whereNull('company_id')->orWhere('company_id', $this->actor->companyId()))
            ->get(['id', 'name', 'code']);

        return compact('assignments', 'roles');
    }

    public function change(string $user, string $role, bool $enabled, array $rights): void
    {
        abort_unless($this->actor->allows('access.assignments.manage') && $this->actor->actorId() !== $user, 403);
        $roles = $this->directory()['roles'];
        abort_unless($roles->contains('id', $role), 403);
        $active = $this->assignments()->where('a.principal_id', $user)->lockForUpdate()->get(['a.id', 'a.role_id', 'r.code', 'a.is_default', 'a.meta']);
        abort_if($active->contains(fn ($r) => ! in_array($r->code, ['employee', 'department_head'], true)), 403);
        $existing = $active->firstWhere('role_id', $role);
        $base = $this->db->table('access.user_role_assignments')->where('company_id', $this->actor->companyId());
        if (! $enabled) {
            abort_if(! $existing || $existing->is_default || count($active) < 2, 409);
            $base->where('id', $existing->id)->update(['revoked_at' => now()]);
        } elseif ($existing) {
            $base->where('id', $existing->id)->update(['meta' => json_encode($rights + json_decode($existing->meta, true, flags: JSON_THROW_ON_ERROR), JSON_THROW_ON_ERROR), 'updated_at' => now()]);
        } else {
            $base->insert(['principal_type' => 'user', 'principal_id' => $user, 'company_id' => $this->actor->companyId(),
                'role_id' => $role, 'meta' => json_encode($rights, JSON_THROW_ON_ERROR),
                'is_default' => count($active) === 0, 'granted_by_principal_id' => $this->actor->actorId()]);
        }
        $this->db->table('access.epoch_fence')->insertOrIgnore(['company_id' => $this->actor->companyId(), 'principal_type' => 'user', 'principal_id' => $user]);
        $this->db->table('access.epoch_fence')->where('company_id',$this->actor->companyId())
            ->where('principal_type','user')->where('principal_id',$user)->increment('access_epoch');
    }
}
