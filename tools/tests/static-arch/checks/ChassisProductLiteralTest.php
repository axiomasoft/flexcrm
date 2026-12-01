<?php

declare(strict_types=1);

namespace FlexCrm\Gate;

final class ChassisProductLiteralTest
{
    /** @param list<string> $paths @param list<array> $verticals */
    public static function violations(array $paths, array $verticals): array
    {
        $tokens = ['construction', 'smeta', 'ks2', 'ks3', '421pr', 'gge'];
        $prefixes = ['cns[_.]'];
        foreach ($verticals as $vertical) {
            foreach ($vertical['owns_schemas'] as $schema) {
                $prefixes[] = preg_quote($schema, '~').'(?![a-z0-9_])';
            }
            foreach ($vertical['owns_prefixes'] as $prefix) {
                $prefixes[] = preg_quote($prefix, '~');
            }
        }
        $pattern = '~(?<![a-z0-9])(?:'.implode('|', $prefixes).'|(?:'.implode('|', $tokens).')(?![a-z0-9]))~i';
        $violations = [];
        foreach ($paths as $path) {
            $source = file_get_contents($path);
            requireThat(is_string($source), "Cannot read $path");
            if (preg_match($pattern, $source, $match) === 1) {
                $violations[] = "$path contains vertical literal {$match[0]}";
            }
        }

        return $violations;
    }
}
