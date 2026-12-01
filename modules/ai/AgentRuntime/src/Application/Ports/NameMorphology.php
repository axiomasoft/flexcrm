<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Application\Ports;

interface NameMorphology
{
    /** @return array<string, string> */
    public function variants(#[\SensitiveParameter] string $name): array;

    public function inflect(#[\SensitiveParameter] string $name, string $case): ?string;
}
