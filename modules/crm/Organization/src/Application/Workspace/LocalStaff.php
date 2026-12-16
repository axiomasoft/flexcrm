<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Workspace;

use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\StateMachine\StateMachine;
use FlexChassis\Kernel\StateMachine\TransitionGraph;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use Illuminate\Database\Connection;

final readonly class LocalStaff
{
    public function __construct(private Connection $db, private AccessProof $actor) {}

    public function reserve(string $operation, string $email): array
    {
        abort_unless($this->actor->allows('org.users.manage') && $this->actor->allows('access.assignments.manage'), 403);
        $role = $this->db->table('access.roles')->where('code', 'employee')->where('azguard_panel', 'crm')
            ->whereNull('company_id')->whereNull('deleted_at')->where('is_archived', false)->value('id') ?? abort(403);
        $company = $this->actor->companyId();
        $key = hash('sha256', implode('/', [$company, $this->actor->actorId(), $operation, $email]));
        $this->db->table('org.invitations')->insertOrIgnore(['id' => UuidV7::generate(), 'delivery_email' => $email,
            'company_id' => $company, 'intended_role_id' => $role, 'invited_by_user_id' => $this->actor->actorId(),
            'token_hash' => '\x'.$key, 'expires_at' => now()->addHour()]);
        $invite = $this->db->table('org.invitations')->where('company_id', $company)->where('token_hash', '\x'.$key)
            ->where('expires_at', '>', now())->first(['id', 'status']) ?? abort(409);
        abort_unless(in_array($invite->status, ['pending', 'accepted'], true), 409);

        return ['id' => $invite->id, 'role' => $role, 'accepted' => $invite->status === 'accepted'];
    }

    public function provision(string $id, string $name, string $email, string $role): void
    {
        $company = $this->actor->companyId();
        $this->db->table('org.users')->insertOrIgnore(['id' => $id, 'full_name' => $name, 'email' => $email, 'is_company_owner' => false]);
        abort_unless($this->db->table('org.users')->where('id', $id)->where('email_normalized', $email)->exists(), 409);
        $this->db->table('org.company_members')->insertOrIgnore(['company_id' => $company, 'user_id' => $id, 'is_default' => true]);
        $this->db->table('access.user_role_assignments')->insertOrIgnore([
            'company_id' => $company, 'principal_type' => 'user', 'principal_id' => $id, 'role_id' => $role, 'is_default' => true,
            'meta' => '{"chat_write":true,"task_submit":true}', 'origin' => 'provisioning', 'granted_by_principal_id' => $this->actor->actorId(),
        ]);
    }

    public function accept(string $id): void
    {
        $query = $this->db->table('org.invitations')->where('company_id', $this->actor->companyId())->where('id', $id);
        $invite = (clone $query)->lockForUpdate()->first(['id', 'status']) ?? abort(404);
        if ($invite->status === 'accepted') {
            return;
        }
        abort_unless($invite->status === 'pending', 409);
        $machine = new StateMachine(TransitionGraph::fromArray(['pending' => ['accepted']]), app(StateMachineSqlGuard::class),
            ['org.invitations'], $this->db, gucName: 'flexcrm.fsm_guard_token');
        $count = $machine->fire($invite, 'accepted', fn () => $query->where('status', 'pending')
            ->update(['status' => 'accepted', 'accepted_at' => now(), 'accepted_by_identity_id' => $id]));
        abort_unless($count === 1,409);
    }
}
