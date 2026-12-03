<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Application\Actions;

use DateTimeInterface;
use FlexCrm\Modules\Identity\Application\Ports\Clock;
use FlexCrm\Modules\Identity\Application\Ports\IdGenerator;
use FlexCrm\Modules\Identity\Application\Ports\IdentityRepository;
use FlexCrm\Modules\Identity\Application\Ports\MembershipRepository;
use FlexCrm\Modules\Identity\Application\Ports\PersonalAccessTokenRepository;
use FlexCrm\Modules\Identity\Application\Ports\TransactionManager;
use FlexCrm\Modules\Identity\Domain\PatPolicy;

final readonly class IssuePersonalAccessTokenAction
{
    public function __construct(
        private TransactionManager $transactions,
        private IdentityRepository $identities,
        private MembershipRepository $memberships,
        private PersonalAccessTokenRepository $tokens,
        private IdGenerator $ids,
        private Clock $clock,
    ) {}

    /**
     * Company, role and abilities must be authorized by the tenant caller before issuance.
     *
     * @param  list<string>  $abilities
     * @return array<string, mixed>
     */
    public function execute(
        string $identity,
        string $account,
        string $company,
        string $role,
        string $name,
        array $abilities,
        int $ttl,
    ): array {
        $token = 'flx_pat_'.bin2hex(random_bytes(32));
        $abilities = PatPolicy::abilities($abilities);
        $ttl = PatPolicy::ttl($ttl);

        return $this->transactions->transaction(function () use ($identity, $account, $company, $role, $name, $abilities, $ttl, $token): array {
            $this->identities->lockActiveById($identity);
            $membership = $this->memberships->requireActiveAccount($identity, $account);
            $id = $this->ids->uuidV7();
            $created = $this->clock->now();
            $expires = $created->modify('+'.$ttl.' seconds');
            $this->tokens->insertToken([
                'id' => $id,
                'tokenable_id' => $identity,
                'account_id' => $account,
                'company_id' => $company,
                'active_role_id' => $role,
                'issued_account_epoch' => (int) $membership->account_revocation_epoch,
                'name' => $name,
                'token' => hash('sha256', $token),
                'abilities' => json_encode($abilities, JSON_THROW_ON_ERROR),
                'created_at' => $created,
                'expires_at' => $expires,
            ]);

            return [
                'token_id' => $id,
                'token' => $token,
                'principal_type' => 'api_key',
                'account_id' => $account,
                'company_id' => $company,
                'active_role_id' => $role,
                'abilities' => $abilities,
                'expires_at' => $expires->format(DateTimeInterface::ATOM),
            ];
        });
    }
}
