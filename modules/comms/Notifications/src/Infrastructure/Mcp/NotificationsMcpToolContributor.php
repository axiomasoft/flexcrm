<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Infrastructure\Mcp;

final class NotificationsMcpToolContributor
{
    /** @return list<array<string, mixed>> */
    public function __invoke(): array
    {
        $file = dirname(__DIR__, 6).'/contracts/comms/mcp-tools.json';
        $json = file_get_contents($file);
        if ($json === false) {
            throw new \RuntimeException('The frozen Comms MCP catalog is unavailable.');
        }

        return array_values(array_filter(json_decode($json, true, flags: JSON_THROW_ON_ERROR),
            static fn (array $tool): bool => str_starts_with($tool['name'], 'ntf.')));
    }
}
