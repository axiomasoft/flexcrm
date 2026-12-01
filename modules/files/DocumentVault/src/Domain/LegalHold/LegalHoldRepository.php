<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Domain\LegalHold;

use FlexChassis\Kernel\Scope\ScopeContext;

interface LegalHoldRepository
{
    /** @param list<string> $nodes An empty list selects the entire drive. */
    public function blocksDeletion(string $company, string $drive, array $nodes): bool;

    public function place(ScopeContext $scope, LegalHoldPlacement $hold): string;
}
