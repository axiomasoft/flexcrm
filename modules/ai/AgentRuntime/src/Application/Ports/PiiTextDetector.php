<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Application\Ports;

use FlexCrm\Modules\AgentRuntime\Domain\PiiMatch;

interface PiiTextDetector
{
    /** @return list<PiiMatch> */
    public function detect(#[\SensitiveParameter] string $text): array;
}
