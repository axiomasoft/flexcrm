<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Application\Token;

interface SheetEntitlementReader
{
    public function allows(string $account): bool;
}
