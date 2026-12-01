<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\ModelTransports;

interface ModelHttp
{
    /** @param array<string, string> $headers @return array<string, mixed> */
    public function request(string $method, string $url, #[\SensitiveParameter] array $headers, #[\SensitiveParameter] ?string $body, int $deadline): array;
}
