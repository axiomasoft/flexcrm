<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Domain\Shared;

interface IdleTransactionPort
{
    public function assertIdle(): void;
}
