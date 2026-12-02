<?php

declare(strict_types=1);

namespace FlexCrm\Gate;

final class VerticalZeroCorePollutionGate
{
    /** @param list<string> $core @param list<string> $verticalFiles */
    public static function violations(array $core, array $verticalFiles, array $verticals, array $schema, array $packman): array
    {
        $violations = ChassisProductLiteralCheck::violations($core, $verticals);
        if (($schema['auto_load_migrations'] ?? null) !== false
            || ($schema['ddl_mode'] ?? null) !== 'schema_set_managed'
            || ($packman['schema'] ?? null) !== $schema
            || ($packman['modules']['ddl_mode'] ?? null) !== 'schema_set_managed') {
            $violations[] = 'Packman vendor migration loading or runtime DDL is enabled.';
        }
        foreach ($core as $path) {
            if (self::namespaceRoots(self::source($path)) !== []) {
                $violations[] = "$path depends on a vertical.";
            }
        }
        foreach ($verticalFiles as $path) {
            $source = self::source($path);
            $normalized = str_replace('\\', '/', $path);
            $owner = preg_match('~/modules/verticals/([^/]+)/~', $normalized, $ownerMatch) === 1
                ? $ownerMatch[1]
                : basename(explode('/src/', $normalized, 2)[0]);
            if (array_diff(self::namespaceRoots($source), [$owner]) !== []) {
                $violations[] = "$path depends on a sibling vertical.";
            }
            if (preg_match('/\bInTransactionPort\b/', $source) === 1) {
                $violations[] = "$path references an in-transaction exemption.";
            }
            if (preg_match('/(?:[\x27\x22]status[\x27\x22]\s*=>|->status\s*=)\s*[\x27\x22](?:published|active)[\x27\x22]/i', $source) === 1
                && preg_match('/(?:process|workflow)\w*template|proc_(?:defs|versions)/i', $source) === 1) {
                $violations[] = "$path seeds a non-draft process template.";
            }
        }

        return $violations;
    }

    private static function namespaceRoots(string $source): array
    {
        preg_match_all('~\bFlexCrm\\\\+Verticals\\\\+([A-Za-z][A-Za-z0-9_]*)~i', $source, $matches);

        return array_unique($matches[1]);
    }

    private static function source(string $path): string
    {
        $source = file_get_contents($path);
        requireThat(is_string($source), "Cannot read $path");

        return $source;
    }
}
