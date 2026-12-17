<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Workspace;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Organization\Application\InvitationService;
use FlexCrm\Modules\Organization\Application\Ports\OrgInvitationRepository;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransaction;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\Organization\Contracts\MemberAuthority;

/** Local Identity creates a new principal with the invitation ID. All seat and membership changes stay in Organization. */
final readonly class LocalStaff
{
    public function __construct(
        private OrgTransaction $transactions,
        private OrgInvitationRepository $invitations,
        private InvitationService $service,
        private MemberAuthority $authority,
    ) {}

    public function reserve(AccessProof $actor, string $operation, string $email, \Closure $seatLimit): array
    {
        abort_unless($actor->allows('org.users.manage') && $actor->allows('access.assignments.manage'), 403);
        $role = $this->transactions->run(static fn ($db) => $db->table('access.roles')->where('code', 'employee')
            ->where('azguard_panel', 'crm')->whereNull('company_id')->whereNull('deleted_at')->where('is_archived', false)
            ->value('id') ?? abort(403));
        $input = ['delivery_email' => $email, 'target_role_id' => $role, 'expires_in_seconds' => 3600];
        $authorize = $this->authority->prepare($actor, 'org.member.invite', $input);
        $company = $actor->companyId();
        $key = hash('sha256', implode('/', [$company, $actor->actorId(), $operation, $email]));

        return $this->transactions->run(function ($db) use ($authorize, $company, $actor, $role, $key, $email, $input, $seatLimit): array {
            $authorize();
            $this->authority->assertAssignable($company, $role);
            $invite = $db->table('org.invitations')->where('company_id', $company)->where('token_hash', '\x'.$key)
                ->where('invited_by_user_id', $actor->actorId())->where('intended_role_id', $role)->first(['id', 'status']);
            if ($invite !== null) {
                $state = $this->invitations->findAndLockInvitation($company, $invite->id, $role);
                abort_unless($state && ($state['status'] === 'accepted' || ($state['status'] === 'pending'
                    && strtotime($state['expires_at']) > time())), 409);

                return ['id' => $invite->id, 'role' => $role, 'accepted' => $state['status'] === 'accepted'];
            }
            $address = $this->invitations->reserveAddress($actor->accountId(), $company, $email, $seatLimit(),
                ['actor' => $actor->actorId(), 'local' => $key, 'input' => $input]);
            $id = UuidV7::generate();
            $this->invitations->insertInvitation($id, $company, $email, $key, $role, null, $actor->actorId(), gmdate('c', time() + 3600));
            $this->invitations->settleAddress($address, $id);

            return ['id' => $id, 'role' => $role, 'accepted' => false];
        });
    }

    public function accept(array $claims, array $invite, string $name, string $email): void
    {
        $this->service->accept($claims, [
            'invitation_id' => $invite['id'], 'identity_id' => $invite['id'], 'target_role_id' => $invite['role'],
            'profile' => ['full_name' => $name, 'email' => $email, 'locale' => 'ru', 'timezone' => 'Europe/Moscow', 'profile_version' => 1],
        ]);
    }
}
