<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sites\Infrastructure\Repositories;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Sites\Application\Dtos\SavePageRevisionInput;
use FlexCrm\Modules\Sites\Application\Dtos\SiteBlockInput;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use stdClass;

final readonly class SavePageRevisionRepository
{
    private const array ALLOWED_BLOCK_TYPES = ['hero', 'text', 'image', 'button', 'columns', 'spacer', 'form'];
    private const array URL_PROP_KEYS = ['url', 'href', 'src', 'ctaurl', 'buttonurl', 'link', 'targeturl'];
    private const array ASSET_REF_KEYS = ['assetref', 'vaulterref', 'coverref'];
    private const string BLOCK_ID_PATTERN = '/\A[A-Za-z0-9_-]{1,64}\z/';
    private const string PROP_KEY_PATTERN = '/\A[a-zA-Z][a-zA-Z0-9_]{0,63}\z/';
    private const string UNSAFE_KEY_PATTERN = '/\A(?:on[a-z]+|innerhtml|outerhtml|srcdoc|dangerouslysetinnerhtml|formaction|style)\z/i';
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';
    private const int MAX_BLOCKS = 200;
    private const int MAX_TITLE_LENGTH = 200;
    private const int MAX_PROP_DEPTH = 6;
    private const int MAX_PROP_KEYS = 50;
    private const int MAX_LIST_ITEMS = 100;
    private const int MAX_STRING_BYTES = 10000;

    public function __construct(private Closure|ConnectionInterface $db) {}

    /** @return array<string, mixed> */
    public function createPage(
        string $companyId,
        string $actorId,
        string $siteId,
        int $schemaVersion,
        string $title,
        array $blocks,
        ?string $operationId = null,
        ?ConnectionInterface $connection = null,
    ): array {
        $this->assertSchemaVersion($schemaVersion);
        $cleanTitle = $this->normalizeTitle($title);
        $sanitized = $this->sanitizeBlocks($blocks);
        $blocksJson = $this->encodeBlocks($sanitized);
        $digestHex = $this->digestHex($schemaVersion, $cleanTitle, $sanitized);
        $db = $connection ?? $this->resolveConnection();

        return $db->transaction(static function () use ($db, $companyId, $actorId, $siteId, $schemaVersion, $cleanTitle, $sanitized, $blocksJson, $digestHex, $operationId): array {
            $site = $db->selectOne(
                'SELECT id FROM sites.sites WHERE company_id = ?::uuid AND id = ?::uuid FOR KEY SHARE',
                [$companyId, $siteId],
            );
            if ($site === null) {
                throw new DomainProblem(ProblemCategory::NotFound, 'sites.site_not_found', 'Site not found.');
            }

            $pageId = (string) Str::uuid7();
            $revisionId = (string) Str::uuid7();

            $db->insert(
                'INSERT INTO sites.pages (company_id, id, site_id, editor_id, draft_no, version)'
                .' VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, NULL, 1)',
                [$companyId, $pageId, $siteId, $actorId],
            );
            $db->insert(
                'INSERT INTO sites.page_versions (company_id, id, site_id, page_id, revision_no, title, blocks, digest, schema_version)'
                .' VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, 1, ?, ?::jsonb, decode(?, \'hex\'), ?)',
                [$companyId, $revisionId, $siteId, $pageId, $cleanTitle, $blocksJson, $digestHex, $schemaVersion],
            );
            $db->update(
                'UPDATE sites.pages SET draft_no = 1, editor_id = ?::uuid, updated_at = pg_catalog.clock_timestamp()'
                .' WHERE company_id = ?::uuid AND site_id = ?::uuid AND id = ?::uuid AND version = 1',
                [$actorId, $companyId, $siteId, $pageId],
            );

            return [
                'id' => $revisionId,
                'siteId' => $siteId,
                'pageId' => $pageId,
                'revisionNo' => 1,
                'title' => $cleanTitle,
                'schemaVersion' => $schemaVersion,
                'blocks' => $sanitized,
                'version' => 1,
                'digest' => $digestHex,
                'operationId' => $operationId,
            ];
        });
    }

    /** @return array<string, mixed> */
    public function save(
        string $companyId,
        string $actorId,
        SavePageRevisionInput $input,
        ?string $operationId = null,
        ?ConnectionInterface $connection = null,
    ): array {
        if ($input->expectedVersion <= 0) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.version_invalid', 'Expected version must be positive.');
        }
        if ($input->copyFromRevision !== null && $input->restoreFromRevision !== null) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.validation_failed', 'Specify at most one of copyFromRevision or restoreFromRevision.');
        }
        $sourceRevisionId = $input->restoreFromRevision ?? $input->copyFromRevision;
        $isRestore = $input->restoreFromRevision !== null;
        if ($sourceRevisionId !== null && preg_match(self::UUID_PATTERN, $sourceRevisionId) !== 1) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.validation_failed', 'Invalid source revision ID.');
        }

        if ($sourceRevisionId === null) {
            $this->assertSchemaVersion($input->schemaVersion);
            $cleanTitle = $this->normalizeTitle($input->title);
            $sanitized = $this->sanitizeBlocks($input->blocks);
            $blocksJson = $this->encodeBlocks($sanitized);
            $digestHex = $this->digestHex($input->schemaVersion, $cleanTitle, $sanitized);
            $schemaVersion = $input->schemaVersion;
        } else {
            $cleanTitle = null;
            $sanitized = null;
            $blocksJson = null;
            $digestHex = null;
            $schemaVersion = null;
        }
        $db = $connection ?? $this->resolveConnection();

        return $db->transaction(function () use ($db, $companyId, $actorId, $input, $sourceRevisionId, $isRestore, $cleanTitle, $sanitized, $blocksJson, $digestHex, $schemaVersion, $operationId): array {
            $page = $db->selectOne(
                'SELECT * FROM sites.pages WHERE company_id = ?::uuid AND site_id = ?::uuid AND id = ?::uuid FOR UPDATE',
                [$companyId, $input->siteId, $input->pageId],
            );
            if ($page === null) {
                throw new DomainProblem(ProblemCategory::NotFound, 'sites.page_not_found', 'Site page not found.');
            }
            if ((int) $page->version !== $input->expectedVersion) {
                throw new DomainProblem(
                    ProblemCategory::Conflict,
                    'sites.version_conflict',
                    'Page version conflict.',
                    context: ['currentVersion' => (int) $page->version],
                );
            }

            if ($sourceRevisionId !== null) {
                $source = $isRestore
                    ? $db->selectOne(
                        'SELECT title, blocks, schema_version AS "schemaVersion" FROM sites.page_versions'
                        .' WHERE company_id = ?::uuid AND site_id = ?::uuid AND page_id = ?::uuid AND id = ?::uuid',
                        [$companyId, $input->siteId, $input->pageId, $sourceRevisionId],
                    )
                    : $db->selectOne(
                        'SELECT title, blocks, schema_version AS "schemaVersion" FROM sites.page_versions'
                        .' WHERE company_id = ?::uuid AND site_id = ?::uuid AND id = ?::uuid',
                        [$companyId, $input->siteId, $sourceRevisionId],
                    );
                if ($source === null) {
                    throw new DomainProblem(ProblemCategory::NotFound, 'sites.revision_not_found', 'Source page revision not found.');
                }
                $rawBlocks = is_string($source->blocks)
                    ? json_decode($source->blocks, true, 16, JSON_THROW_ON_ERROR)
                    : $source->blocks;
                if (!is_array($rawBlocks)) {
                    throw new DomainProblem(ProblemCategory::Validation, 'sites.blocks_invalid', 'Source revision blocks are invalid.');
                }
                $schemaVersion = (int) $source->schemaVersion;
                $this->assertSchemaVersion($schemaVersion);
                $cleanTitle = $this->normalizeTitle(trim($input->title) !== '' ? $input->title : (string) $source->title);
                $sanitized = $this->sanitizeBlocks($rawBlocks);
                $blocksJson = $this->encodeBlocks($sanitized);
                $digestHex = $this->digestHex($schemaVersion, $cleanTitle, $sanitized);
            }

            $revisionNo = ((int) ($db->scalar(
                'SELECT COALESCE(max(revision_no), 0) FROM sites.page_versions'
                .' WHERE company_id = ?::uuid AND site_id = ?::uuid AND page_id = ?::uuid',
                [$companyId, $input->siteId, $input->pageId],
            ) ?? 0)) + 1;
            $revisionId = (string) Str::uuid7();

            $db->insert(
                'INSERT INTO sites.page_versions (company_id, id, site_id, page_id, revision_no, title, blocks, digest, schema_version)'
                .' VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?, ?::jsonb, decode(?, \'hex\'), ?)',
                [$companyId, $revisionId, $input->siteId, $input->pageId, $revisionNo, $cleanTitle, $blocksJson, $digestHex, $schemaVersion],
            );
            $updated = $db->update(
                'UPDATE sites.pages SET draft_no = ?, version = version + 1, editor_id = ?::uuid, updated_at = pg_catalog.clock_timestamp()'
                .' WHERE company_id = ?::uuid AND site_id = ?::uuid AND id = ?::uuid AND version = ?',
                [$revisionNo, $actorId, $companyId, $input->siteId, $input->pageId, $input->expectedVersion],
            );
            if ($updated !== 1) {
                throw new DomainProblem(ProblemCategory::Conflict, 'sites.version_conflict', 'Page version conflict.');
            }

            return [
                'id' => $revisionId,
                'siteId' => $input->siteId,
                'pageId' => $input->pageId,
                'revisionNo' => $revisionNo,
                'title' => $cleanTitle,
                'schemaVersion' => $schemaVersion,
                'blocks' => $sanitized,
                'version' => $input->expectedVersion + 1,
                'digest' => $digestHex,
                'operationId' => $operationId,
            ];
        });
    }

    /**
     * @param array<mixed> $blocks
     * @return list<array{id: string, type: string, props: array<string, mixed>}>
     */
    public function sanitizeBlocks(array $blocks): array
    {
        if (!array_is_list($blocks)) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.blocks_invalid', 'Blocks must be a list.');
        }
        if (count($blocks) > self::MAX_BLOCKS) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.blocks_invalid', 'Too many blocks.');
        }

        $result = [];
        foreach ($blocks as $block) {
            if ($block instanceof SiteBlockInput) {
                $id = $block->id;
                $type = $block->type;
                $props = $block->props;
            } elseif (is_array($block)) {
                $id = $block['id'] ?? null;
                $type = $block['type'] ?? null;
                $props = $block['props'] ?? [];
            } else {
                throw new DomainProblem(ProblemCategory::Validation, 'sites.blocks_invalid', 'Unsupported block entry.');
            }

            if (!is_string($type) || !in_array($type, self::ALLOWED_BLOCK_TYPES, true)) {
                throw new DomainProblem(ProblemCategory::Validation, 'sites.blocks_invalid', 'Unsupported block type.');
            }

            if ($id === null) {
                $blockId = (string) Str::uuid7();
            } elseif (is_string($id) && preg_match(self::BLOCK_ID_PATTERN, $id) === 1) {
                $blockId = $id;
            } else {
                throw new DomainProblem(ProblemCategory::Validation, 'sites.blocks_invalid', 'Invalid block id.');
            }

            if (!is_array($props) || ($props !== [] && array_is_list($props))) {
                throw new DomainProblem(ProblemCategory::Validation, 'sites.blocks_invalid', 'Block properties must be an object.');
            }

            /** @var array<string, mixed> $cleanProps */
            $cleanProps = $this->sanitizeMap($props, 0);
            $result[] = ['id' => $blockId, 'type' => $type, 'props' => $cleanProps];
        }

        return $result;
    }

    private function resolveConnection(): ConnectionInterface
    {
        return $this->db instanceof Closure ? ($this->db)() : $this->db;
    }

    private function assertSchemaVersion(int $schemaVersion): void
    {
        if ($schemaVersion <= 0) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.schema_version_invalid', 'Schema version must be positive.');
        }
    }

    private function normalizeTitle(string $title): string
    {
        if (!mb_check_encoding($title, 'UTF-8')) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.title_invalid', 'Page title must be valid UTF-8.');
        }
        $trimmed = trim($title);
        $length = mb_strlen($trimmed, 'UTF-8');
        if ($length < 1 || $length > self::MAX_TITLE_LENGTH) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.title_invalid', 'Page title must be between 1 and 200 characters.');
        }
        if (preg_match('/[\x00-\x1F\x7F<>]/', $trimmed) === 1) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.title_invalid', 'Page title contains forbidden characters.');
        }

        return $trimmed;
    }

    /**
     * @param array<mixed> $map
     * @return array<string, mixed>
     */
    private function sanitizeMap(array $map, int $depth): array
    {
        if ($depth > self::MAX_PROP_DEPTH) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.blocks_invalid', 'Block properties nesting too deep.');
        }
        if (count($map) > self::MAX_PROP_KEYS) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.blocks_invalid', 'Too many block properties.');
        }

        $clean = [];
        foreach ($map as $key => $value) {
            if (!is_string($key) || preg_match(self::PROP_KEY_PATTERN, $key) !== 1 || preg_match(self::UNSAFE_KEY_PATTERN, $key) === 1) {
                throw new DomainProblem(ProblemCategory::Validation, 'sites.blocks_invalid', 'Unsafe block property key.');
            }
            $clean[$key] = $this->sanitizeValue($value, $key, $depth + 1);
        }

        return $clean;
    }

    private function sanitizeValue(mixed $value, string $key, int $depth): mixed
    {
        if ($depth > self::MAX_PROP_DEPTH) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.blocks_invalid', 'Block properties nesting too deep.');
        }
        if ($value === null || is_bool($value) || is_int($value)) {
            return $value;
        }
        if (is_float($value)) {
            if (!is_finite($value)) {
                throw new DomainProblem(ProblemCategory::Validation, 'sites.blocks_invalid', 'Non-finite number in block properties.');
            }

            return $value;
        }
        if (is_string($value)) {
            return $this->sanitizeString($value, $key);
        }
        if (is_array($value)) {
            if (array_is_list($value)) {
                if (count($value) > self::MAX_LIST_ITEMS) {
                    throw new DomainProblem(ProblemCategory::Validation, 'sites.blocks_invalid', 'Block property list too long.');
                }

                return array_map(fn (mixed $item): mixed => $this->sanitizeValue($item, $key, $depth + 1), $value);
            }

            return $this->sanitizeMap($value, $depth);
        }

        throw new DomainProblem(ProblemCategory::Validation, 'sites.blocks_invalid', 'Unsupported block property value type.');
    }

    private function sanitizeString(string $value, string $key): string
    {
        if (strlen($value) > self::MAX_STRING_BYTES || !mb_check_encoding($value, 'UTF-8')) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.blocks_invalid', 'Invalid string in block properties.');
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.blocks_invalid', 'Control characters are forbidden in block properties.');
        }

        $lowerKey = strtolower($key);
        if (in_array($lowerKey, self::ASSET_REF_KEYS, true)) {
            if (preg_match(self::UUID_PATTERN, $value) !== 1) {
                throw new DomainProblem(ProblemCategory::Validation, 'sites.blocks_invalid', 'Asset reference must be a valid UUID.');
            }

            return strtolower($value);
        }

        if (preg_match('/[<>]|\\\\u003[ce]|&#|&(?:lt|gt);/i', $value) === 1) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.blocks_invalid', 'Unsafe block properties.');
        }

        $decoded = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $compact = preg_replace('/[\s\x00-\x20]+/', '', $decoded) ?? $decoded;
        if (str_contains($decoded, '<') || str_contains($decoded, '>') || preg_match('/(?:javascript|data|vbscript):/i', $compact) === 1) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.blocks_invalid', 'Unsafe block properties.');
        }

        $encoded = json_encode($value, JSON_THROW_ON_ERROR);
        if (preg_match('/\\\\u003[ce]/i', $encoded) === 1) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.blocks_invalid', 'Unsafe block properties.');
        }

        if (in_array($lowerKey, self::URL_PROP_KEYS, true)) {
            $this->assertSafeUrl($value);
        }

        return $value;
    }

    private function assertSafeUrl(string $value): void
    {
        if ($value === '') {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.blocks_invalid', 'Unsafe URL in block properties.');
        }
        if (str_starts_with($value, '/')) {
            if (str_starts_with($value, '//') || str_contains($value, '\\')) {
                throw new DomainProblem(ProblemCategory::Validation, 'sites.blocks_invalid', 'Unsafe URL in block properties.');
            }

            return;
        }
        if (str_starts_with($value, '#')) {
            if (preg_match('/\A#[A-Za-z0-9._-]{1,128}\z/', $value) !== 1) {
                throw new DomainProblem(ProblemCategory::Validation, 'sites.blocks_invalid', 'Unsafe URL in block properties.');
            }

            return;
        }
        $parts = parse_url($value);
        if (!is_array($parts)) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.blocks_invalid', 'Unsafe URL in block properties.');
        }
        $scheme = isset($parts['scheme']) ? strtolower((string) $parts['scheme']) : '';
        if (!in_array($scheme, ['http', 'https'], true) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.blocks_invalid', 'Unsafe URL in block properties.');
        }
    }

    /**
     * @param list<array{id: string, type: string, props: array<string, mixed>}> $blocks
     */
    private function encodeBlocks(array $blocks): string
    {
        $encoded = array_map(
            static fn (array $block): array => [
                'id' => $block['id'],
                'type' => $block['type'],
                'props' => $block['props'] === [] ? new stdClass() : $block['props'],
            ],
            $blocks,
        );

        return json_encode($encoded, JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<array{id: string, type: string, props: array<string, mixed>}> $blocks
     */
    private function digestHex(int $schemaVersion, string $title, array $blocks): string
    {
        $encoded = array_map(
            static fn (array $block): array => [
                'id' => $block['id'],
                'type' => $block['type'],
                'props' => $block['props'] === [] ? new stdClass() : $block['props'],
            ],
            $blocks,
        );

        return hash('sha256', json_encode([
            'schemaVersion' => $schemaVersion,
            'title' => $title,
            'blocks' => $encoded,
        ], JSON_THROW_ON_ERROR));
    }
}
