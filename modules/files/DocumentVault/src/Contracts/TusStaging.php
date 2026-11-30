<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Contracts;

interface TusStaging
{
    public function open(TusSession $session, int $deadline): StagedUpload;
}
