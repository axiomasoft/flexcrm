<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Domain\Exchange;

final class DocxLimits
{
    public const int ENTRIES = 2_000;
    public const int BYTES = 50 * 1024 * 1024;
    public const int RATIO = 100;
    public const int TIMEOUT_SECONDS = 60;
    public const string PROFILE = 'standard';
}
