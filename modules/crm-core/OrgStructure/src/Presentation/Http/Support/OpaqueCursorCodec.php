<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Presentation\Http\Support;

use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgProblem;
use Illuminate\Database\Query\Builder;
use JsonException;
use SodiumException;

final readonly class OpaqueCursorCodec
{
    public function __construct(private string $secret)
    {
        if (strlen($secret) < 32) {
            throw new \InvalidArgumentException('The cursor signing key must contain at least 32 bytes.');
        }
    }

    public function encode(string $scope, string $sort, string $id, bool $previous): string
    {
        $body = json_encode([$scope, $sort, $id, $previous], JSON_THROW_ON_ERROR);

        return self::base64(hash_hmac('sha256', $body, $this->secret, true).$body);
    }

    /** @return array{string, string, bool}|null */
    public function decode(mixed $cursor, string $scope): ?array
    {
        if ($cursor === null) {
            return null;
        }
        if (!is_string($cursor) || strlen($cursor) > 4096 || preg_match('/\A[A-Za-z0-9_-]+\z/', $cursor) !== 1) {
            throw new OrgProblem('invalid_cursor', 400);
        }
        try {
            $raw = sodium_base642bin($cursor, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
            $body = substr($raw, 32);
            if (self::base64($raw) !== $cursor || !hash_equals(hash_hmac('sha256', $body, $this->secret, true), substr($raw, 0, 32))) {
                throw new OrgProblem('invalid_cursor', 400);
            }
            $values = json_decode($body, true, 4, JSON_THROW_ON_ERROR);
            if (is_array($values) && array_is_list($values)
                && count($values) === 4 && $values[0] === $scope && is_string($values[1])
                && is_string($values[2]) && is_bool($values[3])) {
                return [$values[1], $values[2], $values[3]];
            }
        } catch (JsonException|SodiumException) {
            throw new OrgProblem('invalid_cursor', 400);
        }

        throw new OrgProblem('invalid_cursor', 400);
    }

    /**
     * @param list<array> $rows
     * @param callable(array): array{string, string} $key
     */
    public function page(array $rows, int $limit, string $scope, ?array $cursor, callable $key): array
    {
        $previous = $cursor[2] ?? false;
        $extra = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        if ($previous) {
            $rows = array_reverse($rows);
        }
        $first = $rows[0] ?? null;
        $last = $rows[array_key_last($rows)] ?? null;
        $next = $previous ? $cursor !== null : $extra;
        $prev = $previous ? $extra : $cursor !== null;
        $firstKey = $first === null ? null : $key($first);
        $lastKey = $last === null ? null : $key($last);

        return [
            'data' => $rows,
            'meta' => [
                'next_cursor' => $next && $lastKey !== null ? $this->encode($scope, $lastKey[0], $lastKey[1], false) : null,
                'prev_cursor' => $prev && $firstKey !== null ? $this->encode($scope, $firstKey[0], $firstKey[1], true) : null,
                'has_more' => $next && $last !== null,
                'limit' => $limit,
            ],
        ];
    }

    public function select(Builder $query, string $sort, string $id, ?array $cursor, int $limit): array
    {
        $descending = $cursor[2] ?? false;
        if ($cursor !== null) {
            $operator = $descending ? '<' : '>';
            $query->where(function (Builder $where) use ($sort, $id, $operator, $cursor): void {
                $where->where($sort, $operator, $cursor[0])->orWhere(
                    static fn (Builder $tie) => $tie->where($sort, $cursor[0])->where($id, $operator, $cursor[1]),
                );
            });
        }
        $direction = $descending ? 'desc' : 'asc';

        return $query->orderBy($sort, $direction)->orderBy($id, $direction)->limit($limit + 1)->get()->all();
    }

    private static function base64(string $value): string
    {
        return sodium_bin2base64($value, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }
}
