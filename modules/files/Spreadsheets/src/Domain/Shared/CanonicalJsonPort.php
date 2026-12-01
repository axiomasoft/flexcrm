<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Domain\Shared;

use stdClass;

interface CanonicalJsonPort
{
    public function canonicalize(string $raw): string;

    public function sha256(stdClass $document): string;
}
