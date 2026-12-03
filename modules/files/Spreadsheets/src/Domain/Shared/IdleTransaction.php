<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Domain\Shared;

interface IdleTransaction
{
    public function assertIdle(): void;
}
