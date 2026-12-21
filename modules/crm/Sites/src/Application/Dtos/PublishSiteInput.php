<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sites\Application\Dtos;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

final readonly class PublishSiteInput
{
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';
    private const int MAX_PAGES = 200;

    /**
     * @param list<array{path: string, pageId: string, revisionNo: int}> $pageRevisions
     * @param array<string, mixed>|null $storeBinding
     */
    public function __construct(
        public string $siteId,
        public int $expectedVersion,
        public array $pageRevisions,
        public bool $confirmed = true,
        public ?array $storeBinding = null,
    ) {
        if (preg_match(self::UUID_PATTERN, $siteId) !== 1) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.site_id_invalid', 'Valid siteId UUID is required.');
        }
        if ($expectedVersion < 1) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.expected_version_invalid', 'expectedVersion must be a positive integer.');
        }
        if ($pageRevisions === [] || count($pageRevisions) > self::MAX_PAGES) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.release_pages_invalid', 'A release must contain between 1 and 200 pages.');
        }
    }

    /**
     * @param list<array<string, mixed>> $rawPages
     * @param array<string, mixed>|null $storeBinding
     */
    public static function fromRaw(
        string $siteId,
        int $expectedVersion,
        array $rawPages,
        bool $confirmed = true,
        ?array $storeBinding = null,
    ): self {
        if ($rawPages === [] || count($rawPages) > self::MAX_PAGES) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.release_pages_invalid', 'A release must contain between 1 and 200 pages.');
        }

        $normalized = [];
        $seenPaths = [];
        $homeCount = 0;

        foreach ($rawPages as $entry) {
            if (!is_array($entry)) {
                throw new DomainProblem(ProblemCategory::Validation, 'sites.release_pages_invalid', 'Each page revision entry must be an object.');
            }
            $rawPath = $entry['path'] ?? null;
            $pageId = $entry['pageId'] ?? null;
            $revisionNo = $entry['revisionNo'] ?? null;

            if (!is_string($rawPath) || !is_string($pageId) || preg_match(self::UUID_PATTERN, $pageId) !== 1 || !is_int($revisionNo) || $revisionNo < 1) {
                throw new DomainProblem(ProblemCategory::Validation, 'sites.release_pages_invalid', 'Each page revision requires valid path, pageId, and revisionNo.');
            }

            $path = self::normalizePath($rawPath);
            if (isset($seenPaths[$path])) {
                throw new DomainProblem(ProblemCategory::Validation, 'sites.duplicate_page_path', sprintf('Duplicate page path "%s" in release.', $path));
            }
            $seenPaths[$path] = true;
            if ($path === '/') {
                $homeCount++;
            }

            $normalized[] = [
                'path' => $path,
                'pageId' => strtolower($pageId),
                'revisionNo' => $revisionNo,
            ];
        }

        if ($homeCount !== 1) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.home_page_required', 'A release must define exactly one home page at "/".');
        }

        usort($normalized, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));

        return new self(strtolower($siteId), $expectedVersion, $normalized, $confirmed, $storeBinding);
    }

    public static function normalizePath(string $raw): string
    {
        $path = trim($raw);
        if ($path === '' || strlen($path) > 1024 || $path[0] !== '/') {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.page_path_invalid', 'Page path must start with "/" and be at most 1024 characters.');
        }
        if (str_contains($path, '..') || str_contains($path, '\\') || preg_match('/[\x00-\x1F\x7F?#]/', $path) === 1) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.page_path_invalid', 'Page path contains forbidden characters.');
        }
        $path = preg_replace('#/+#', '/', $path) ?? $path;
        if ($path !== '/' && str_ends_with($path, '/')) {
            $path = rtrim($path, '/');
        }
        if (preg_match('/\A\/(?:[a-zA-Z0-9._~-]+(?:\/[a-zA-Z0-9._~-]+)*)?\z/', $path) !== 1) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.page_path_invalid', 'Page path contains invalid URL segments.');
        }

        return $path;
    }
}
