<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Dtos;

use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final readonly class ReadDrivePageInput
{
    public function __construct(
        public string $driveId,
        public ?string $parentId = null,
        public ?string $q = null,
        public ?string $kind = null,
        public ?string $cursor = null,
        public int $limit = 50,
        public string $sort = 'name',
        public bool $starred = false,
    ) {
        if (!self::uuid($driveId) || ($parentId !== null && !self::uuid($parentId))
            || ($q !== null && (mb_strlen($q) > 255 || !mb_check_encoding($q, 'UTF-8')))
            || ($kind !== null && !in_array($kind, ['folder', 'file', 'document'], true))
            || $limit < 1 || $limit > 200 || !in_array($sort, ['name', 'modified', 'starred'], true)) {
            throw new UnprocessableEntityHttpException();
        }
    }

    public static function fromRequest(Request $request): self
    {
        $data = self::query($request, ['driveId', 'parentId', 'q', 'kind', 'cursor', 'limit', 'sort', 'starred']);
        if ((isset($data['starred']) && !in_array($data['starred'], ['1', 'true', '0', 'false'], true))
            || (isset($data['q']) && mb_strlen($data['q']) > 180)
            || (isset($data['sort']) && !in_array($data['sort'], ['name', 'modified'], true))) {
            throw new UnprocessableEntityHttpException();
        }

        return new self(
            $data['driveId'] ?? '', $data['parentId'] ?? null, $data['q'] ?? null, $data['kind'] ?? null,
            $data['cursor'] ?? null, self::limit($data['limit'] ?? '50'), $data['sort'] ?? 'name', in_array($data['starred'] ?? '0', ['1', 'true'], true),
        );
    }

    public static function query(Request $request, array $allowed): array
    {
        $query = (string) $request->server->get('QUERY_STRING');
        $pairs = $query === '' ? [] : explode('&', $query);
        $parsed = $request->query();
        if (count($pairs) !== count($parsed) || array_diff(array_keys($parsed), $allowed)
            || array_any($pairs, static fn (string $pair): bool => !in_array(explode('=', $pair, 2)[0], $allowed, true))
            || !array_all($parsed, static fn (mixed $value): bool => is_string($value))
            || (isset($parsed['cursor']) && !preg_match('/\A[A-Za-z0-9_-]{1,4096}\z/', $parsed['cursor']))) {
            throw new UnprocessableEntityHttpException();
        }

        return $parsed;
    }

    public static function limit(string $value, int $max = 100): int
    {
        $limit = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $max]]);
        if ($limit === false) {
            throw new UnprocessableEntityHttpException();
        }

        return $limit;
    }

    public static function uuid(string $value): bool
    {
        return preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/D', $value) === 1;
    }
}
