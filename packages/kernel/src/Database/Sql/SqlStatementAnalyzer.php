<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\Database\Sql;

use FlexChassis\Kernel\Database\DirectStateMutationException;

final class SqlStatementAnalyzer
{
    private const string TOKEN_PATTERN = <<<'REGEX'
        ~\G(?:\s+|--[^\r\n]*|/\*|[Uu]&"(?:""|[^"]++)*+"|[Uu]&'(?:''|[^\']++)*+'|[Ee]'(?:\\.|''|[^'\\]++)*+'|'(?:''|[^\']++)*+'|"(?:""|[^"]++)*+"|\$(?:[a-zA-Z_][a-zA-Z_0-9]*)?\$|[a-zA-Z_\x80-\xff][a-zA-Z_0-9$\x80-\xff]*|.)~s
        REGEX;

    public static function analyze(string $sql): SqlStatementAnalysis
    {
        $tokens = self::tokenize($sql);
        $count = count($tokens);
        $cteNames = [];
        $tableRefs = [];
        $mutations = [];

        $i = 0;
        while ($i < $count) {
            $tok = $tokens[$i];

            // 1. CTE declarations: WITH [RECURSIVE] cte_name [(cols)] AS [NOT] [MATERIALIZED] (...)
            if ($tok === 'with') {
                $pos = $i + 1;
                if (($tokens[$pos] ?? null) === 'recursive') {
                    ++$pos;
                }
                while ($pos < $count && self::isIdentifierToken($tokens[$pos])) {
                    $cteName = strtolower(self::unquoteIdentifier($tokens[$pos]));
                    $look = $pos + 1;
                    if (($tokens[$look] ?? null) === '(') {
                        $look = self::skipBalancedParens($tokens, $look);
                    }
                    if (($tokens[$look] ?? null) === 'as') {
                        $cteNames[$cteName] = true;
                        ++$look;
                        if (($tokens[$look] ?? null) === 'not') {
                            ++$look;
                        }
                        if (($tokens[$look] ?? null) === 'materialized') {
                            ++$look;
                        }
                        if (($tokens[$look] ?? null) === '(') {
                            // Do NOT skip the CTE body in outer loop — inner SELECT/UPDATE/DELETE/INSERT must be inspected.
                            $endBody = self::skipBalancedParens($tokens, $look);
                            if (($tokens[$endBody] ?? null) === ',') {
                                $pos = $endBody + 1;

                                continue;
                            }
                        }
                    }
                    break;
                }
                ++$i;

                continue;
            }

            // 2. FROM / JOIN (ignore IS [NOT] DISTINCT FROM and EXTRACT/TRIM/SUBSTRING/OVERLAY/POSITION(... FROM ...))
            if ($tok === 'from' || $tok === 'join') {
                $prev = $i > 0 ? $tokens[$i - 1] : null;
                if ($tok === 'from' && ($prev === 'distinct' || self::isInsideFunctionFrom($tokens, $i))) {
                    ++$i;

                    continue;
                }
                $pos = $i + 1;
                if (($tokens[$pos] ?? null) === 'only') {
                    ++$pos;
                }
                if (($tokens[$pos] ?? null) === 'lateral') {
                    ++$pos;
                }
                [$ref, $next] = self::readTableReference($tokens, $pos, $tok);
                if ($ref !== null) {
                    $tableRefs[] = $ref;
                    if ($tok === 'from') {
                        $scan = self::skipTableAlias($tokens, $next);
                        while (($tokens[$scan] ?? null) === ',') {
                            $cPos = $scan + 1;
                            if (($tokens[$cPos] ?? null) === 'only') {
                                ++$cPos;
                            }
                            if (($tokens[$cPos] ?? null) === 'lateral') {
                                ++$cPos;
                            }
                            [$cRef, $cNext] = self::readTableReference($tokens, $cPos, 'from');
                            if ($cRef === null) {
                                break;
                            }
                            $tableRefs[] = $cRef;
                            $scan = self::skipTableAlias($tokens, $cNext);
                        }
                    }
                }
                ++$i;

                continue;
            }

            // 3. DELETE FROM [ONLY] <table>
            if ($tok === 'delete' && ($tokens[$i + 1] ?? null) === 'from') {
                $pos = $i + 2;
                if (($tokens[$pos] ?? null) === 'only') {
                    ++$pos;
                }
                [$ref, $next] = self::readTableReference($tokens, $pos, 'delete');
                if ($ref !== null) {
                    $tableRefs[] = $ref;
                }
                $i = max($i + 1, $next);

                continue;
            }

            // 4. UPDATE [ONLY] <table> [[AS] alias] SET ...
            if ($tok === 'update') {
                $prev = $i > 0 ? $tokens[$i - 1] : null;
                if ($prev === 'do' || $prev === 'then' || $prev === 'for') {
                    ++$i;

                    continue;
                }
                $pos = $i + 1;
                if (($tokens[$pos] ?? null) === 'only') {
                    ++$pos;
                }
                [$ref, $pos] = self::readTableReference($tokens, $pos, 'update');
                if ($ref !== null) {
                    $tableRefs[] = $ref;
                    if (($tokens[$pos] ?? null) === '*') {
                        ++$pos;
                    }
                    $pos = self::skipTableAlias($tokens, $pos, stopOn: ['set']);
                    if (($tokens[$pos] ?? null) === 'set') {
                        [$cols] = self::parseSetAssignments($tokens, $pos + 1);
                        if ($cols !== []) {
                            $mutations[] = new SqlColumnMutation($ref->schema, $ref->table, $cols);
                        }
                        $i = $pos + 1;

                        continue;
                    }
                }
                ++$i;

                continue;
            }

            // 5. INSERT INTO <table> ... [ON CONFLICT ... DO UPDATE SET ...]
            if ($tok === 'insert' && ($tokens[$i + 1] ?? null) === 'into') {
                [$ref, $pos] = self::readTableReference($tokens, $i + 2, 'into');
                if ($ref !== null) {
                    $tableRefs[] = $ref;
                    $depth = 0;
                    for ($j = $pos; $j < $count; ++$j) {
                        if ($tokens[$j] === '(') {
                            ++$depth;
                        } elseif ($tokens[$j] === ')') {
                            if ($depth === 0) {
                                break;
                            }
                            --$depth;
                        } elseif ($depth === 0 && $tokens[$j] === ';') {
                            break;
                        } elseif (
                            $depth === 0
                            && $tokens[$j] === 'do'
                            && ($tokens[$j + 1] ?? null) === 'update'
                            && ($tokens[$j + 2] ?? null) === 'set'
                        ) {
                            [$cols, $nextPos] = self::parseSetAssignments($tokens, $j + 3);
                            if ($cols !== []) {
                                $mutations[] = new SqlColumnMutation($ref->schema, $ref->table, $cols);
                            }
                            $j = $nextPos - 1;
                        }
                    }
                }
                ++$i;

                continue;
            }

            // 6. MERGE INTO [ONLY] <table> ... WHEN ... THEN UPDATE SET ...
            if ($tok === 'merge' && ($tokens[$i + 1] ?? null) === 'into') {
                $pos = $i + 2;
                if (($tokens[$pos] ?? null) === 'only') {
                    ++$pos;
                }
                [$ref, $pos] = self::readTableReference($tokens, $pos, 'merge');
                if ($ref !== null) {
                    $tableRefs[] = $ref;
                    $depth = 0;
                    for ($j = $pos; $j < $count; ++$j) {
                        if ($tokens[$j] === '(') {
                            ++$depth;
                        } elseif ($tokens[$j] === ')') {
                            if ($depth === 0) {
                                break;
                            }
                            --$depth;
                        } elseif ($depth === 0 && $tokens[$j] === ';') {
                            break;
                        } elseif (
                            $depth === 0
                            && $tokens[$j] === 'then'
                            && ($tokens[$j + 1] ?? null) === 'update'
                            && ($tokens[$j + 2] ?? null) === 'set'
                        ) {
                            [$cols, $nextPos] = self::parseSetAssignments($tokens, $j + 3);
                            if ($cols !== []) {
                                $mutations[] = new SqlColumnMutation($ref->schema, $ref->table, $cols);
                            }
                            $j = $nextPos - 1;
                        }
                    }
                }
                ++$i;

                continue;
            }

            // 7. TRUNCATE [TABLE] [ONLY] <table> / LOCK [TABLE] [ONLY] <table> / COPY <table>
            if ($tok === 'truncate' || $tok === 'lock' || $tok === 'copy') {
                $pos = $i + 1;
                if (($tokens[$pos] ?? null) === 'table') {
                    ++$pos;
                }
                if (($tokens[$pos] ?? null) === 'only') {
                    ++$pos;
                }
                [$ref] = self::readTableReference($tokens, $pos, $tok);
                if ($ref !== null) {
                    $tableRefs[] = $ref;
                }
                ++$i;

                continue;
            }

            ++$i;
        }

        $filteredRefs = [];
        foreach ($tableRefs as $ref) {
            if ($ref->schema === null && isset($cteNames[$ref->table])) {
                continue;
            }
            $filteredRefs[] = $ref;
        }

        return new SqlStatementAnalysis(array_keys($cteNames), $filteredRefs, $mutations);
    }

    /** @return list<string> */
    public static function tokenize(string $sql): array
    {
        $tokens = [];
        $offset = 0;
        $length = strlen($sql);

        while ($offset < $length) {
            if (preg_match(self::TOKEN_PATTERN, $sql, $match, offset: $offset) !== 1) {
                throw new DirectStateMutationException('Cannot tokenize SQL statement.');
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
                    throw new DirectStateMutationException('Unterminated SQL block comment rejected.');
                }

                continue;
            }
            if (trim($token) === '' || str_starts_with($token, '--')) {
                continue;
            }
            if ($token === '"' || $token === "'") {
                throw new DirectStateMutationException('Unterminated SQL quoted literal or identifier rejected.');
            }
            if ($token[0] === '$' && strlen($token) >= 2) {
                $end = strpos($sql, $token, $offset);
                if ($end === false) {
                    throw new DirectStateMutationException('Unterminated dollar-quoted string rejected.');
                }
                $offset = $end + strlen($token);
                $tokens[] = "''";

                continue;
            }
            if (strlen($token) >= 3 && ($token[0] === 'u' || $token[0] === 'U') && $token[1] === '&') {
                if ($token[2] === '"') {
                    throw new DirectStateMutationException('Unicode escaped SQL identifiers (U&"...") are forbidden.');
                }
                $tokens[] = "''";

                continue;
            }
            if ($token[0] === "'" || (strlen($token) > 1 && $token[1] === "'" && ($token[0] === 'e' || $token[0] === 'E'))) {
                $tokens[] = "''";

                continue;
            }

            $tokens[] = $token[0] === '"' ? $token : strtolower($token);
        }

        return $tokens;
    }

    /**
     * @param  list<string>  $tokens
     * @return array{0: ?SqlTableReference, 1: int}
     */
    private static function readTableReference(array $tokens, int $pos, string $clause): array
    {
        if (! isset($tokens[$pos]) || $tokens[$pos] === '(' || ! self::isIdentifierToken($tokens[$pos])) {
            return [null, $pos];
        }

        $rejectFunctionCalls = $clause === 'from' || $clause === 'join';
        $first = strtolower(self::unquoteIdentifier($tokens[$pos]));
        ++$pos;

        if (($tokens[$pos] ?? null) === '.' && isset($tokens[$pos + 1]) && self::isIdentifierToken($tokens[$pos + 1])) {
            $second = strtolower(self::unquoteIdentifier($tokens[$pos + 1]));
            $pos += 2;
            if ($rejectFunctionCalls && ($tokens[$pos] ?? null) === '(') {
                return [null, $pos];
            }

            return [new SqlTableReference($first, $second, $clause), $pos];
        }

        if ($rejectFunctionCalls && ($tokens[$pos] ?? null) === '(') {
            return [null, $pos];
        }

        return [new SqlTableReference(null, $first, $clause), $pos];
    }

    /**
     * @param  list<string>  $tokens
     * @param  list<string>  $stopOn
     */
    private static function skipTableAlias(array $tokens, int $pos, array $stopOn = []): int
    {
        $clauseStops = [
            'where', 'join', 'inner', 'left', 'right', 'full', 'cross', 'natural',
            'on', 'using', 'group', 'order', 'having', 'limit', 'offset', 'union',
            'intersect', 'except', 'returning', 'set', 'values', 'for', 'window', ';', ')', ',',
            ...$stopOn,
        ];
        if (($tokens[$pos] ?? null) === 'as' && isset($tokens[$pos + 1])) {
            return $pos + 2;
        }
        if (isset($tokens[$pos]) && ! in_array($tokens[$pos], $clauseStops, true) && self::isIdentifierToken($tokens[$pos])) {
            return $pos + 1;
        }

        return $pos;
    }

    /** @param list<string> $tokens */
    private static function isInsideFunctionFrom(array $tokens, int $fromIndex): bool
    {
        $depth = 0;
        for ($k = $fromIndex - 1; $k >= 0; --$k) {
            if ($tokens[$k] === ';' && $depth === 0) {
                return false;
            }
            if ($tokens[$k] === ')') {
                ++$depth;
            } elseif ($tokens[$k] === '(') {
                if ($depth === 0) {
                    $fn = $tokens[$k - 1] ?? null;

                    return in_array($fn, ['extract', 'trim', 'substring', 'overlay', 'position'], true);
                }
                --$depth;
            }
        }

        return false;
    }

    /** @param list<string> $tokens */
    private static function skipBalancedParens(array $tokens, int $openIndex): int
    {
        $depth = 0;
        $count = count($tokens);
        for ($k = $openIndex; $k < $count; ++$k) {
            if ($tokens[$k] === '(') {
                ++$depth;
            } elseif ($tokens[$k] === ')') {
                --$depth;
                if ($depth === 0) {
                    return $k + 1;
                }
            }
        }

        return $count;
    }

    /**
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
                    $j = $i + 1;
                    while ($j < $count && $tokens[$j] !== ')') {
                        if (self::isIdentifierToken($tokens[$j])) {
                            $columns[] = strtolower(self::unquoteIdentifier($tokens[$j]));
                        }
                        ++$j;
                    }
                    $i = $j + 1;
                    if (($tokens[$i] ?? null) === '=') {
                        ++$i;
                    }
                    $expectTarget = false;

                    continue;
                }
                if (self::isIdentifierToken($tok)) {
                    $col = strtolower(self::unquoteIdentifier($tok));
                    $j = $i + 1;
                    while ($j < $count && $tokens[$j] === '[') {
                        $bDepth = 1;
                        ++$j;
                        while ($j < $count && $bDepth > 0) {
                            $bDepth += $tokens[$j] === '[' ? 1 : ($tokens[$j] === ']' ? -1 : 0);
                            ++$j;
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
                ++$depth;
            } elseif ($tok === ')') {
                $depth = max(0, $depth - 1);
            } elseif ($tok === ',' && $depth === 0) {
                $expectTarget = true;
            }
            ++$i;
        }

        return [$columns, $i];
    }

    public static function isIdentifierToken(string $token): bool
    {
        if ($token === '') {
            return false;
        }
        if ($token[0] === '"' && strlen($token) >= 2) {
            return true;
        }

        return preg_match('/\A[a-z_][a-z0-9_$]*\z/', $token) === 1;
    }

    public static function unquoteIdentifier(string $identifier): string
    {
        return ($identifier !== '' && $identifier[0] === '"')
            ? str_replace('""', '"', substr($identifier, 1, -1))
            : $identifier;
    }
}
