<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Application\Ports;

use FlexCrm\Modules\AgentRuntime\Domain\PiiMatch;

interface OfflinePiiDetector
{
    /** @return list<PiiMatch> Byte spans in UTF-8. */
    public function detect(#[\SensitiveParameter] string $text): array;
}
