<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Application\Actions;

use DateTimeInterface;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\ClockPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\IdGeneratorPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\IdentityRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\InvitationRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\TransactionManagerPort;
use FlexCrm\Modules\GlobalIdentity\Contracts\SignedIdentityTokens;

final readonly class IssueInvitationAction
{
    public function __construct(
        private TransactionManagerPort $transactions,
        private IdentityRepositoryPort $identities,
        private InvitationRepositoryPort $invitations,
        private SignedIdentityTokens $signer,
        private IdGeneratorPort $ids,
        private ClockPort $clock,
    ) {}

    /**
     * @param  array{kid: string, key: string}  $key
     * @return array{invitation_id: string, expires_at: string, invitation_token: string}
     */
    public function execute(
        string $account,
        string $company,
        string $role,
        string $inviter,
        string $email,
        int $ttl,
        array $key,
    ): array {
        return $this->transactions->transaction(function () use ($account, $company, $role, $inviter, $email, $ttl, $key): array {
            $this->identities->lockActiveById($inviter);
            $id = $this->ids->uuidV7();
            $expires = $this->clock->now()->modify('+'.$ttl.' seconds');
            $this->invitations->insertInvitation($id, $account, $company, $role, $inviter, $email, $expires);

            return [
                'invitation_id' => $id,
                'expires_at' => $expires->format(DateTimeInterface::ATOM),
                'invitation_token' => $this->signer->seal($key, 'identity-invitation+jwt', [
                    'jti' => $id,
                    'aud' => $account,
                    'company_id' => $company,
                    'exp' => $expires->getTimestamp(),
                ]),
            ];
        });
    }
}
