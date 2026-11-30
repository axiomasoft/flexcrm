<?php

declare(strict_types=1);

namespace FlexChassis\Runtime;

use RuntimeException;

final class SqlTokens
{
    /**
     * Skip comments (including nested block comments) and replace string bodies with a placeholder.
     * Preserve quoted identifiers separately from unquoted PostgreSQL keywords.
     *
     * @return list<string>
     */
    public static function read(string $sql): array
    {
        $tokens = [];
        $offset = 0;
        $pattern = <<<'REGEX'
            ~\G(?:\s+|--[^\r\n]*|/\*|[Uu]&"(?:""|[^"]++)*+"|[Uu]&'(?:''|[^']++)*+'|[Ee]'(?:\\.|''|[^'\\]++)*+'|'(?:''|[^']++)*+'|"(?:""|[^"]++)*+"|\$(?:[a-zA-Z_][a-zA-Z_0-9]*)?\$|[a-zA-Z_\x80-\xff][a-zA-Z_0-9$\x80-\xff]*|.)~s
            REGEX;
        while ($offset < strlen($sql)) {
            if (preg_match($pattern, $sql, $match, offset: $offset) !== 1) {
                throw new RuntimeException('Cannot tokenize SQL.');
            }
            $token = $match[0];
            $offset += strlen($token);
            if ($token === '/*') {
                $depth = 1;
                while ($depth > 0 && preg_match('~/\*|\*/~', $sql, $comment, PREG_OFFSET_CAPTURE, $offset) === 1) {
                    [$delimiter, $position] = $comment[0];
                    $offset = $position + 2;
                    $depth += $delimiter === '/*' ? 1 : -1;
                }
                if ($depth > 0) {
                    throw new RuntimeException('Unterminated SQL comment.');
                }
                continue;
            }
            if (trim($token) === '' || str_starts_with($token, '--')) {
                continue;
            }
            if (strlen($token) >= 3 && in_array($token[0], ['u', 'U'], true) && $token[1] === '&') {
                if ($token[2] === '"') {
                    throw new RuntimeException('Unicode escaped SQL identifiers (U&"...") are forbidden in runtime SQL.');
                }
                $token = "''";
            } elseif ($token[0] === '$' && strlen($token) >= 2) {
                $end = strpos($sql, $token, $offset);
                if ($end === false) {
                    throw new RuntimeException('Unterminated dollar-quoted SQL string.');
                }
                $offset = $end + strlen($token);
                $token = "''";
            } elseif ($token[0] === "'" || (strlen($token) > 1 && $token[1] === "'" && in_array($token[0], ['e', 'E'], true))) {
                $token = "''";
            }
            $tokens[] = $token[0] === '"' ? $token : strtolower($token);
        }

        return $tokens;
    }
}
