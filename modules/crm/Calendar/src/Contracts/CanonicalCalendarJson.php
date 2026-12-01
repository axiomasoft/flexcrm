<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Contracts;

interface CanonicalCalendarJson
{
    public function digest(array $semantics): string;
}
