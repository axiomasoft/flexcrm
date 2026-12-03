<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Infrastructure;

use FlexCrm\Modules\Identity\Application\Actions\AcceptInvitationAction;
use FlexCrm\Modules\Identity\Application\Actions\IssueInvitationAction;
use FlexCrm\Modules\Identity\Contracts\SignedIdentityTokens;
use FlexCrm\Modules\Identity\Contracts\TenantInvitationAcceptor;
use FlexCrm\Modules\Identity\Infrastructure\Adapters\OutboxIdentityEventPublisher;
use FlexCrm\Modules\Identity\Infrastructure\Adapters\PostgresTransactionManager;
use FlexCrm\Modules\Identity\Infrastructure\Adapters\SystemClock;
use FlexCrm\Modules\Identity\Infrastructure\Adapters\UuidV7Generator;
use FlexCrm\Modules\Identity\Infrastructure\Repositories\PostgresIdentityRepository;
use FlexCrm\Modules\Identity\Infrastructure\Repositories\PostgresInvitationRepository;
use FlexCrm\Modules\Identity\Infrastructure\Repositories\PostgresMembershipRepository;

final readonly class InvitationService
{
    private IssueInvitationAction $issueAction;
    private AcceptInvitationAction $acceptAction;

    public function __construct(
        IdentityDatabase $database,
        IdentityService $_identities,
        IdentityEvents $events,
        SignedIdentityTokens $signer,
    ) {
        $transactions = new PostgresTransactionManager($database);
        $identities = new PostgresIdentityRepository($database);
        $memberships = new PostgresMembershipRepository($database);
        $invitations = new PostgresInvitationRepository($database);
        $publisher = new OutboxIdentityEventPublisher($database, $events);
        $clock = new SystemClock();

        $this->issueAction = new IssueInvitationAction(
            $transactions, $identities, $invitations, $signer, new UuidV7Generator(), $clock,
        );
        $this->acceptAction = new AcceptInvitationAction(
            $transactions, $identities, $memberships, $invitations, $publisher, $signer, $clock,
        );
    }

    /**
     * @param  array{kid: string, key: string}  $key
     * @return array{invitation_id: string, expires_at: string, invitation_token: string}
     */
    public function issue(string $account, string $company, string $role, string $inviter, string $email, int $ttl, array $key): array
    {
        return $this->issueAction->execute($account, $company, $role, $inviter, $email, $ttl, $key);
    }

    /** @return array{account_id: string, company_id: string, org_user_id: string} */
    public function accept(string $identity, string $token, TenantInvitationAcceptor $tenant, string $idempotencyKey): array
    {
        return $this->acceptAction->execute($identity, $token, $tenant, $idempotencyKey);
    }
}
