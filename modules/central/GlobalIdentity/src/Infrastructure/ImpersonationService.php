<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure;

use FlexCrm\Modules\GlobalIdentity\Application\Actions\GrantImpersonationAction;
use FlexCrm\Modules\GlobalIdentity\Application\Actions\MintImpersonationAssertionAction;

final readonly class ImpersonationService
{
    public function __construct(
        private GrantImpersonationAction $grantAction,
        private MintImpersonationAssertionAction $mintAction,
    ) {}

    public function grant(string $support, string $approver, string $target, string $account, string $ticket, string $reason, int $ttl): string
    {
        return $this->grantAction->execute($support, $approver, $target, $account, $ticket, $reason, $ttl);
    }

    public function mint(string $grant, string $authenticatedSupport): string
    {
        return $this->mintAction->execute($grant, $authenticatedSupport);
    }
}
