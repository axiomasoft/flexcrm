<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Dtos;

use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;

final readonly class ReadPipelineViewInput
{
    public const int DEFAULT_LIMIT = 25;
    public const int MAX_LIMIT = 50;

    /** @var list<string> */
    public const array ALLOWED_STATUSES = ['open', 'won', 'lost'];

    /** @var list<string> */
    public const array ALLOWED_SORTS = ['id', 'created_at', 'updated_at', 'amount_minor', 'title'];

    /** @var list<string> */
    public const array ALLOWED_DIRS = ['asc', 'desc'];

    /** @var list<string> */
    public const array ALLOWED_QUERY_KEYS = [
        'after',
        'limit',
        'pipeline_id',
        'stage_id',
        'status',
        'owner_id',
        'search',
        'sort',
        'dir',
    ];

    /** @var list<string> */
    public const array SEARCH_FIELDS = ['title'];

    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i';

    public function __construct(
        public ?string $after = null,
        public int $limit = self::DEFAULT_LIMIT,
        public ?string $pipelineId = null,
        public ?string $stageId = null,
        public ?string $status = null,
        public ?string $ownerId = null,
        public ?string $search = null,
        public string $sort = 'id',
        public string $dir = 'asc',
    ) {
        if ($this->limit < 1 || $this->limit > self::MAX_LIMIT) {
            throw SalesProblems::invalidInput('Limit must be between 1 and 50.');
        }
        foreach ([$this->after, $this->pipelineId, $this->stageId, $this->ownerId] as $uuid) {
            if ($uuid !== null && preg_match(self::UUID_PATTERN, $uuid) !== 1) {
                throw SalesProblems::invalidInput('Invalid UUID query parameter.');
            }
        }
        if ($this->status !== null && !in_array($this->status, self::ALLOWED_STATUSES, true)) {
            throw SalesProblems::invalidInput('Invalid deal status filter.');
        }
        if (!in_array($this->sort, self::ALLOWED_SORTS, true)) {
            throw SalesProblems::invalidInput('Unsupported deal sort field.');
        }
        if (!in_array($this->dir, self::ALLOWED_DIRS, true)) {
            throw SalesProblems::invalidInput('Unsupported sort direction.');
        }
        if ($this->search !== null && (trim($this->search) === '' || mb_strlen($this->search) > 200 || str_contains($this->search, "\0"))) {
            throw SalesProblems::invalidInput('Invalid search query.');
        }
    }

    /** @param array<string, mixed> $query */
    public static function fromQuery(array $query): self
    {
        if (array_diff(array_keys($query), self::ALLOWED_QUERY_KEYS) !== []) {
            throw SalesProblems::invalidInput('Unsupported pipeline view query parameter.');
        }

        $limit = self::DEFAULT_LIMIT;
        if (array_key_exists('limit', $query) && $query['limit'] !== null && $query['limit'] !== '') {
            $rawLimit = $query['limit'];
            if (is_int($rawLimit)) {
                $limit = $rawLimit;
            } elseif (is_string($rawLimit) && preg_match('/\A[0-9]+\z/', $rawLimit) === 1) {
                $limit = (int) $rawLimit;
            } else {
                throw SalesProblems::invalidInput('Limit must be an integer between 1 and 50.');
            }
        }

        return new self(
            after: self::optionalUuid($query, 'after'),
            limit: $limit,
            pipelineId: self::optionalUuid($query, 'pipeline_id'),
            stageId: self::optionalUuid($query, 'stage_id'),
            status: self::optionalString($query, 'status'),
            ownerId: self::optionalUuid($query, 'owner_id'),
            search: self::optionalString($query, 'search', trimValue: true),
            sort: self::optionalString($query, 'sort') ?? 'id',
            dir: strtolower(self::optionalString($query, 'dir') ?? 'asc'),
        );
    }

    /**
     * Returns logical field names touched by active query filters or sort for pre-SQL FLS Anti-Oracle checks.
     *
     * @return list<string>
     */
    public function filteredFields(): array
    {
        $fields = [];
        if ($this->pipelineId !== null) {
            $fields[] = 'pipeline_id';
        }
        if ($this->stageId !== null) {
            $fields[] = 'stage_id';
        }
        if ($this->status !== null) {
            $fields[] = 'status';
        }
        if ($this->ownerId !== null) {
            $fields[] = 'owner_id';
        }
        if ($this->search !== null) {
            array_push($fields, ...self::SEARCH_FIELDS);
        }
        if (in_array($this->sort, ['amount_minor', 'title'], true)) {
            $fields[] = $this->sort;
        }

        return array_values(array_unique($fields));
    }

    /** @param array<string, mixed> $query */
    private static function optionalUuid(array $query, string $key): ?string
    {
        $value = self::optionalString($query, $key);

        return $value === null ? null : strtolower($value);
    }

    /** @param array<string, mixed> $query */
    private static function optionalString(array $query, string $key, bool $trimValue = false): ?string
    {
        if (!array_key_exists($key, $query) || $query[$key] === null || $query[$key] === '') {
            return null;
        }
        if (!is_string($query[$key])) {
            throw SalesProblems::invalidInput(sprintf('Query parameter "%s" must be a string.', $key));
        }
        $value = $trimValue ? trim($query[$key]) : $query[$key];

        return $value === '' ? null : $value;
    }
}
