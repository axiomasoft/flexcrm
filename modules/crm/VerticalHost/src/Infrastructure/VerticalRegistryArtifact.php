<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure;

use FlexCrm\Modules\VerticalHost\Contracts\VerticalDescriptor;
use RuntimeException;

final class VerticalRegistryArtifact
{
    /** @return array<string, VerticalDescriptor> */
    public static function read(string $path, array $manifests, array $reserved): array
    {
        $payload = is_file($path) ? require $path : [];
        if (!is_array($payload['verticals'] ?? null)
            || ($payload['vertical_manifest_digest'] ?? null) !== self::digest($manifests, $reserved)) {
            throw new RuntimeException('Compile the CRM vertical registry before serving vertical requests.');
        }

        return array_map(static fn (array $data): VerticalDescriptor => new VerticalDescriptor(...$data), $payload['verticals']);
    }

    public static function digest(array $manifests, array $reserved): string
    {
        return hash('sha256', serialize([$manifests, $reserved]));
    }
}
