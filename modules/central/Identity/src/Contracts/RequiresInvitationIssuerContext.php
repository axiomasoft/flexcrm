<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Contracts;

interface RequiresInvitationIssuerContext extends TenantInvitationAcceptor
{
    public const array ISSUER_FIELDS = [
        'issuer_cell', 'audience_cell', 'account_id', 'incarnation', 'company_id', 'company_mode',
        'actor_id', 'active_role_id', 'active_role_slug', 'role_revision', 'policy_epoch', 'access_epoch', 'org_epoch',
    ];

    /** Validate the locked invitation before creating a new acceptance claim. */
    public function hasIssuerContext(object $invitation): bool;

    /** Pin the recipient profile in the same transaction that creates the acceptance claim. */
    public function pinAcceptanceProfile(object $invitation, string $identity, string $acceptanceKey): void;

    /** Remove the snapshot in the transaction marking this exact claim accepted. */
    public function forgetAcceptanceProfile(object $invitation): void;

    public function accept(
        string $account,
        string $company,
        string $role,
        string $invitation,
        string $identity,
        ?string $acceptanceKey = null,
        ?string $issuerContext = null,
    ): void;
}
