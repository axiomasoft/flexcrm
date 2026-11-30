<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Contracts;

enum UploadScanVerdict
{
    case Clean;
    case Infected;
    case Unavailable;
}
