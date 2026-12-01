<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\AiBridge;

final readonly class ApprovalRoles
{
    public function __construct(public OfficePrincipal $initiator, public OfficePrincipal $approver) {}
}
