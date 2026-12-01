<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\AiBridge;

use FlexChassis\Kernel\Scope\ScopeContext;
use Vaulter\Ai\Core\Data\CallContext;

final readonly class OfficePrincipal
{
    public function __construct(
        public ScopeContext $scope,
        public CallContext $context,
        public string $identityId,
        public int $policyEpoch,
        public int $tariffEpoch,
        public string $toolScopeHash,
    ) {}
}
