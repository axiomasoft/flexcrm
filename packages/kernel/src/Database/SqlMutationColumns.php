<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\Database;

/** @internal */
final class SqlMutationColumns
{
    /** @return list<array{table: string, columns: list<string>}> */
    public static function columns(string $sql): array
    {
        return self::extractMutatedColumns(self::tokenize($sql));
    }

    /**
     * @return list<string>
     */
    private static function tokenize(string $sql): array
    {
        $tokens = [];
        $offset = 0;
        $length = strlen($sql);
        $pattern = '~\\G(?:\\s+|--[^\\r\\n]*|/\\*|[Uu]&"(?:""|[^"]++)*+"|[Uu]&\'(?:\'\'|[^\']++)*+\'|[Ee]\'(?:\\\\.|\'\'|[^\'\\\\]++)*+\'|\'(?:\'\'|[^\']++)*+\'|"(?:""|[^"]++)*+"|\\$(?:[a-zA-Z_][a-zA-Z_0-9]*)?\\$|[a-zA-Z_\\x80-\\xff][a-zA-Z_0-9$\\x80-\\xff]*|.)~s';

        while ($offset < $length) {
            if (preg_match($pattern, $sql, $match, offset: $offset) !== 1) {
                throw new DirectStateMutationException('Cannot parse SQL for state machine protection.');
            }
            $token = $match[0];
            $offset += strlen($token);

            if ($token === '/*') {
                $depth = 1;
                while ($depth > 0 && preg_match('~/\\*|\\*/~', $sql, $comment, PREG_OFFSET_CAPTURE, $offset) === 1) {
                    [$delimiter, $position] = $comment[0];
                    $offset = $position + 2;
                    $depth += $delimiter === '/*' ? 1 : -1;
                }
                if ($depth > 0) {
                    throw new DirectStateMutationException('Unterminated SQL comment rejected by state machine guard.');
                }

                continue;
            }
            if (trim($token) === '' || str_starts_with($token, '--')) {
                continue;
            }
            if ($token[0] === '$' && strlen($token) >= 2) {
                $end = strpos($sql, $token, $offset);
                if ($end === false) {
                    throw new DirectStateMutationException('Unterminated dollar-quoted string rejected by state machine guard.');
                }
                $offset = $end + strlen($token);
                $tokens[] = "''";

                continue;
            }
            if ((strlen($token) >= 3 && in_array($token[0], ['u', 'U'], true) && $token[1] === '&')) {
                if ($token[2] === '"') {
                    throw new DirectStateMutationException('Unicode escaped SQL identifiers (U&"...") are forbidden by state machine guard.');
                }
                $tokens[] = "''";

                continue;
            }
            if ($token[0] === "'" || (strlen($token) > 1 && $token[1] === "'" && in_array($token[0], ['e', 'E'], true))) {
                $tokens[] = "''";

                continue;
            }

            $tokens[] = $token[0] === '"' ? $token : strtolower($token);
        }

        return $tokens;
    }

    /**
     * @param  list<string>  $tokens
     * @return list<array{table: string, columns: list<string>}>
     */
    private static function extractMutatedColumns(array $tokens): array
    {
        $results = [];
        $count = count($tokens);
        $i = 0;

        while ($i < $count) {
            $tok = $tokens[$i];

            // UPDATE [ONLY] <qualified_table> [[AS] <alias>] SET ...
            if ($tok === 'update') {
                $prev = $i > 0 ? $tokens[$i - 1] : null;
                if ($prev === 'do' || $prev === 'then') {
                    $i++;

                    continue;
                }
                $pos = $i + 1;
                if (($tokens[$pos] ?? null) === 'only') {
                    $pos++;
                }
                [$table, $pos] = self::readQualifiedIdentifier($tokens, $pos);
                if ($table !== null) {
                    if (($tokens[$pos] ?? null) === '*') {
                        $pos++;
                    }
                    if (($tokens[$pos] ?? null) === 'as') {
                        $pos += 2;
                    } elseif (isset($tokens[$pos]) && $tokens[$pos] !== 'set' && self::isIdentifierToken($tokens[$pos])) {
                        $pos++;
                    }
                    if (($tokens[$pos] ?? null) === 'set') {
                        [$cols, $nextPos] = self::parseSetAssignments($tokens, $pos + 1);
                        if ($cols !== []) {
                            $results[] = ['table' => $table, 'columns' => $cols];
                        }
                        $i = $nextPos;

                        continue;
                    }
                }
            }

            // INSERT INTO <qualified_table> ... ON CONFLICT ... DO UPDATE SET ...
            if ($tok === 'insert' && ($tokens[$i + 1] ?? null) === 'into') {
                [$table, $pos] = self::readQualifiedIdentifier($tokens, $i + 2);
                if ($table !== null) {
                    $depth = 0;
                    for ($j = $pos; $j < $count; $j++) {
                        if ($tokens[$j] === '(') {
                            $depth++;
                        } elseif ($tokens[$j] === ')') {
                            $depth = max(0, $depth - 1);
                        } elseif ($depth === 0 && $tokens[$j] === ';') {
                            break;
                        } elseif ($depth === 0 && $tokens[$j] === 'do'
                            && ($tokens[$j + 1] ?? null) === 'update'
                            && ($tokens[$j + 2] ?? null) === 'set') {
                            [$cols, $nextPos] = self::parseSetAssignments($tokens, $j + 3);
                            if ($cols !== []) {
                                $results[] = ['table' => $table, 'columns' => $cols];
                            }
                            $j = $nextPos - 1;
                        }
                    }
                }
            }

            // MERGE INTO [ONLY] <qualified_table> ... WHEN ... THEN UPDATE SET ...
            if ($tok === 'merge' && ($tokens[$i + 1] ?? null) === 'into') {
                $pos = $i + 2;
                if (($tokens[$pos] ?? null) === 'only') {
                    $pos++;
                }
                [$table, $pos] = self::readQualifiedIdentifier($tokens, $pos);
                if ($table !== null) {
                    $depth = 0;
                    for ($j = $pos; $j < $count; $j++) {
                        if ($tokens[$j] === '(') {
                            $depth++;
                        } elseif ($tokens[$j] === ')') {
                            $depth = max(0, $depth - 1);
                        } elseif ($depth === 0 && $tokens[$j] === ';') {
                            break;
                        } elseif ($depth === 0 && $tokens[$j] === 'then'
                            && ($tokens[$j + 1] ?? null) === 'update'
                            && ($tokens[$j + 2] ?? null) === 'set') {
                            [$cols, $nextPos] = self::parseSetAssignments($tokens, $j + 3);
                            if ($cols !== []) {
                                $results[] = ['table' => $table, 'columns' => $cols];
                            }
                            $j = $nextPos - 1;
                        }
                    }
                }
            }

            $i++;
        }

        return $results;
    }

    /**
     * Parses top-level column targets in a SET clause, handling parenthesized expressions
     * (e.g., EXTRACT(EPOCH FROM now()), FILTER (WHERE ...)) and PostgreSQL row assignments
     * `SET (col1, col2) = (...)`.
     *
     * @param  list<string>  $tokens
     * @return array{0: list<string>, 1: int}
     */
    private static function parseSetAssignments(array $tokens, int $start): array
    {
        $columns = [];
        $count = count($tokens);
        $i = $start;
        $expectTarget = true;
        $depth = 0;

        while ($i < $count) {
            $tok = $tokens[$i];

            if ($depth === 0 && in_array($tok, ['from', 'where', 'returning', 'when', ';', ')'], true)) {
                break;
            }

            if ($expectTarget && $depth === 0) {
                if ($tok === '(') {
                    // Multi-column PostgreSQL row assignment: SET (col1, col2) = (...)
                    $j = $i + 1;
                    while ($j < $count && $tokens[$j] !== ')') {
                        if (self::isIdentifierToken($tokens[$j])) {
                            $columns[] = self::unquoteIdentifier($tokens[$j]);
                        }
                        $j++;
                    }
                    $i = $j + 1;
                    if (($tokens[$i] ?? null) === '=') {
                        $i++;
                    }
                    $expectTarget = false;

                    continue;
                }

                if (self::isIdentifierToken($tok)) {
                    $col = self::unquoteIdentifier($tok);
                    $j = $i + 1;
                    // Skip array subscript or indirection before '='
                    while ($j < $count && $tokens[$j] === '[') {
                        $bDepth = 1;
                        $j++;
                        while ($j < $count && $bDepth > 0) {
                            if ($tokens[$j] === '[') {
                                $bDepth++;
                            } elseif ($tokens[$j] === ']') {
                                $bDepth--;
                            }
                            $j++;
                        }
                    }
                    if (($tokens[$j] ?? null) === '=') {
                        $columns[] = $col;
                        $i = $j + 1;
                        $expectTarget = false;

                        continue;
                    }
                }
            }

            if ($tok === '(') {
                $depth++;
            } elseif ($tok === ')') {
                $depth = max(0, $depth - 1);
            } elseif ($tok === ',' && $depth === 0) {
                $expectTarget = true;
            }

            $i++;
        }

        return [$columns, $i];
    }

    /**
     * @param  list<string>  $tokens
     * @return array{0: ?string, 1: int}
     */
    private static function readQualifiedIdentifier(array $tokens, int $pos): array
    {
        if (! isset($tokens[$pos]) || ! self::isIdentifierToken($tokens[$pos])) {
            return [null, $pos];
        }

        $parts = [$tokens[$pos]];
        $pos++;
        while (($tokens[$pos] ?? null) === '.' && isset($tokens[$pos + 1]) && self::isIdentifierToken($tokens[$pos + 1])) {
            $parts[] = $tokens[$pos + 1];
            $pos += 2;
        }

        return [implode('.', $parts), $pos];
    }

    private static function isIdentifierToken(string $token): bool
    {
        if ($token === '') {
            return false;
        }
        if ($token[0] === '"') {
            return true;
        }

        return preg_match('/\A[a-z_][a-z0-9_$]*\z/', $token) === 1;
    }

    public static function unquoteIdentifier(string $identifier): string
    {
        return $identifier[0] === '"' ? str_replace('""', '"', substr($identifier, 1, -1)) : $identifier;
    }
}
