<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure;

use FlexCrm\Modules\GlobalIdentity\Application\Actions\AcceptInvitationAction;
use FlexCrm\Modules\GlobalIdentity\Application\Actions\IssueInvitationAction;
use FlexCrm\Modules\GlobalIdentity\Contracts\SignedIdentityTokens;
use FlexCrm\Modules\GlobalIdentity\Contracts\TenantInvitationAcceptor;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\Adapters\OutboxIdentityEventPublisher;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\Adapters\PostgresTransactionManager;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\Adapters\SystemClock;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\Adapters\UuidV7Generator;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\Repositories\PostgresIdentityRepository;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\Repositories\PostgresInvitationRepository;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\Repositories\PostgresMembershipRepository;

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
