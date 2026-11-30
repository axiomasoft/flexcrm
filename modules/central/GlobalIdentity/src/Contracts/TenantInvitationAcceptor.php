<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Contracts;

interface TenantInvitationAcceptor
{
    /**
     * Confirm durable tenant acceptance for this operation ID, or throw on a definitive denial or
     * uncertain outcome. A retry must reconcile by invitation ID and the same authenticated identity.
     */
    public function accept(string $account, string $company, string $role, string $invitation, string $identity): void;
}
