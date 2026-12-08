<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Domain\Migrations;

use InvalidArgumentException;
use RuntimeException;

/**
 * Fail-closed validator for `architecture/manifests/tenant-migrations.json` (`ADR-N34`, `S00`).
 *
 * Verifies:
 * 1. Schema contract (`schema_version = 1`, `target_pg_major = 19`, `tracking_table = meta.schema_migrations`).
 * 2. Topological DAG ordering: unique strictly-increasing `seq`, acyclic `depends_on` (`seq(dep) < seq(curr)`).
 * 3. Schema ownership invariant: `target_schemas ⊆ owned_schemas(cell)` and disjoint contour ownership.
 * 4. Control-plane exclusion: zero `apps/central/` migrations permitted in the tenant DAG.
 * 5. Exact SHA-256 checksum parity and 100% disk bijection across all tenant migration files.
 */
final readonly class ManifestValidator
{
    /** @var list<string> */
    public const array CANONICAL_PHASES = [
        'bootstrap_meta',
        'kernel_infra',
        'core_cells',
        'vertical_packs',
    ];

    /** @var list<string> */
    public const array CANONICAL_CONTOURS = [
        'crm_core',
        'office_files',
        'messenger',
        'feed',
        'ai_gateway',
    ];

    /** @var list<string> */
    public const array VALID_DDL_PHASES = ['expand', 'validate', 'contract'];

    private const string MIGRATION_ID_PATTERN = '/\A(meta|crm|files|messenger|feed|ai|vertical):[0-9]{4}_[0-9]{2}_[0-9]{2}_[0-9]{6}_[a-z0-9_]+\z/';

    private const string SHA256_PATTERN = '/\A[0-9a-f]{64}\z/';

    private const string SCHEMA_IDENT_PATTERN = '/\A[a-z][a-z0-9_]{0,62}\z/';

    private const string VERTICAL_SLUG_PATTERN = '/\A[a-z][a-z0-9_]{1,47}\z/';

    private const string PATH_ALLOWLIST_PATTERN = '/\A(?:apps\/(?:crm|files|messenger|feed|ai)\/database\/migrations|apps\/crm\/database\/migrations\/(?:mod|integration)|modules\/crm\/[A-Za-z0-9_]+\/src\/Infrastructure\/Migrations|modules\/verticals\/[A-Za-z0-9_]+\/database\/migrations|modules\/verticals\/[A-Za-z0-9_]+\/migrations\/vert-[a-z0-9_-]+|packages\/outbox\/database\/migrations)\/[A-Za-z0-9_]+\.php\z/';

    private const string EXPECTED_SCHEMA_REF = '../schemas/tenant-migrations.schema.json';

    /** @var list<string> */
    private const array TOP_LEVEL_REQUIRED_KEYS = [
        '$schema',
        'schema_version',
        'target_pg_major',
        'tracking_table',
        'role_contours',
        'phases',
        'migrations',
    ];

    /** @var list<string> */
    private const array ENTRY_REQUIRED_KEYS = [
        'seq',
        'migration_id',
        'cell',
        'phase',
        'path',
        'checksum_sha256',
        'target_schemas',
        'ddl_phase',
        'transactional',
        'max_lock_timeout_ms',
        'max_statement_timeout_ms',
        'depends_on',
    ];

    /** @var list<string> */
    private const array ENTRY_ALLOWED_KEYS = [
        'seq',
        'wave',
        'migration_id',
        'cell',
        'vertical_slug',
        'phase',
        'path',
        'checksum_sha256',
        'previous_checksums_sha256',
        'target_schemas',
        'ddl_phase',
        'transactional',
        'max_lock_timeout_ms',
        'max_statement_timeout_ms',
        'depends_on',
    ];

    /**
     * Loads and validates `tenant-migrations.json` from disk against the workspace.
     *
     * @return array<string, mixed>
     */
    public function validateFromWorkspace(
        string $workspaceRoot,
        string $manifestRelativePath = 'architecture/manifests/tenant-migrations.json',
    ): array {
        $manifestPath = rtrim($workspaceRoot, '/').'/'.ltrim($manifestRelativePath, '/');
        if (!is_file($manifestPath) || !is_readable($manifestPath)) {
            throw new RuntimeException("Tenant migrations manifest not found: {$manifestPath}");
        }

        $decoded = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new InvalidArgumentException('Tenant migrations manifest must decode to a JSON object.');
        }

        return $this->validate($decoded, $workspaceRoot);
    }

    /**
     * Validates a decoded manifest array against DAG invariants, ownership, checksums, and disk bijection.
     *
     * @param  array<string, mixed>  $manifest
     * @return array<string, mixed>
     */
    public function validate(array $manifest, string $workspaceRoot, bool $checkDiskBijection = true): array
    {
        $violations = [];

        foreach (array_diff(array_keys($manifest), self::TOP_LEVEL_REQUIRED_KEYS) as $extraKey) {
            $violations[] = "Unexpected top-level manifest property '{$extraKey}'.";
        }
        foreach (self::TOP_LEVEL_REQUIRED_KEYS as $requiredKey) {
            if (!array_key_exists($requiredKey, $manifest)) {
                $violations[] = "Missing required top-level manifest property '{$requiredKey}'.";
            }
        }
        if (($manifest['$schema'] ?? null) !== self::EXPECTED_SCHEMA_REF) {
            $violations[] = sprintf('$schema must equal "%s".', self::EXPECTED_SCHEMA_REF);
        }
        if (($manifest['schema_version'] ?? null) !== 1) {
            $violations[] = 'schema_version must equal 1.';
        }
        if (($manifest['target_pg_major'] ?? null) !== 19) {
            $violations[] = 'target_pg_major must equal 19.';
        }
        if (($manifest['tracking_table'] ?? null) !== ['schema' => 'meta', 'table' => 'schema_migrations']) {
            $violations[] = 'tracking_table must be {"schema":"meta","table":"schema_migrations"}.';
        }
        if (($manifest['phases'] ?? null) !== self::CANONICAL_PHASES) {
            $violations[] = 'phases must strictly equal [bootstrap_meta, kernel_infra, core_cells, vertical_packs].';
        }

        $this->validateAgainstJsonSchema($manifest, $workspaceRoot, $violations);

        $contours = $manifest['role_contours'] ?? null;
        [$cellToContour, $cellOwnedSchemas] = $this->validateRoleContours($contours, $violations);

        $migrations = $manifest['migrations'] ?? null;
        if (!is_array($migrations) || !array_is_list($migrations) || $migrations === []) {
            $violations[] = 'migrations must be a non-empty list.';
            $migrations = [];
        }

        $phaseOrder = array_flip(self::CANONICAL_PHASES);
        $seqById = [];
        $seenSeqs = [];
        $seenPaths = [];
        $prevSeq = 0;
        $previousId = null;
        $currentWave = 1;
        $maxPhaseIdx = 0;

        foreach ($migrations as $index => $entry) {
            if (!is_array($entry)) {
                $violations[] = "migrations[{$index}] must be an object.";
                continue;
            }

            $seq = $entry['seq'] ?? null;
            $id = $entry['migration_id'] ?? null;
            $cell = $entry['cell'] ?? null;
            $phase = $entry['phase'] ?? null;
            $targetSchemas = $entry['target_schemas'] ?? null;
            $ddlPhase = $entry['ddl_phase'] ?? null;
            $transactional = $entry['transactional'] ?? null;
            $lockMs = $entry['max_lock_timeout_ms'] ?? null;
            $stmtMs = $entry['max_statement_timeout_ms'] ?? null;
            $dependsOn = $entry['depends_on'] ?? null;
            $label = is_string($id) ? $id : "index {$index}";

            foreach (array_diff(array_keys($entry), self::ENTRY_ALLOWED_KEYS) as $extraEntryKey) {
                $violations[] = "Unexpected property '{$extraEntryKey}' at migration '{$label}'.";
            }
            foreach (self::ENTRY_REQUIRED_KEYS as $requiredEntryKey) {
                if (!array_key_exists($requiredEntryKey, $entry)) {
                    $violations[] = "Missing required property '{$requiredEntryKey}' at migration '{$label}'.";
                }
            }

            if (!is_int($seq) || $seq < 1) {
                $violations[] = "migrations[{$index}].seq must be an integer >= 1.";
            } elseif (isset($seenSeqs[$seq])) {
                $violations[] = "Duplicate seq {$seq}.";
            } elseif ($seq <= $prevSeq) {
                $violations[] = "migrations[{$index}].seq ({$seq}) must be strictly increasing (> {$prevSeq}).";
            } else {
                $seenSeqs[$seq] = true;
                $prevSeq = $seq;
            }

            if (!is_string($id) || preg_match(self::MIGRATION_ID_PATTERN, $id) !== 1) {
                $violations[] = "Invalid migration_id at index {$index}.";
            } elseif (isset($seqById[$id])) {
                $violations[] = "Duplicate migration_id '{$id}'.";
            } elseif (is_int($seq)) {
                $seqById[$id] = $seq;
            }

            if (!is_string($cell) || !isset($cellToContour[$cell])) {
                $violations[] = "Unknown cell at migration '{$id}'.";
            }

            $wave = array_key_exists('wave', $entry) ? $entry['wave'] : 1;
            if (!is_int($wave) || $wave < $currentWave || $wave > $currentWave + 1) {
                $violations[] = "Invalid migration wave at '{$label}': waves cannot regress or skip a number.";
            } elseif ($wave > $currentWave) {
                if ($previousId === null || !is_array($dependsOn) || !in_array($previousId, $dependsOn, true)) {
                    $violations[] = "Wave {$wave} at '{$label}' must depend on the final migration of the previous wave.";
                }
                $currentWave = $wave;
                $maxPhaseIdx = 0;
            }
            $previousId = is_string($id) ? $id : null;

            if (!is_string($phase) || !isset($phaseOrder[$phase])) {
                $violations[] = "Invalid phase at migration '{$id}'.";
            } else {
                $phaseIdx = $phaseOrder[$phase];
                if ($phaseIdx < $maxPhaseIdx) {
                    $violations[] = "Phase regression at '{$id}': '{$phase}' cannot appear after a later phase.";
                }
                $maxPhaseIdx = max($maxPhaseIdx, $phaseIdx);
            }

            if (array_key_exists('vertical_slug', $entry)) {
                $verticalSlug = $entry['vertical_slug'];
                if (!is_string($verticalSlug) || preg_match(self::VERTICAL_SLUG_PATTERN, $verticalSlug) !== 1) {
                    $violations[] = "Invalid vertical_slug at migration '{$label}'.";
                }
            }

            if ($phase === 'vertical_packs') {
                $verticalSlug = $entry['vertical_slug'] ?? null;
                if (!is_string($verticalSlug) || preg_match(self::VERTICAL_SLUG_PATTERN, $verticalSlug) !== 1) {
                    $violations[] = "vertical_packs migration '{$id}' requires a valid vertical_slug.";
                } elseif (is_array($targetSchemas)) {
                    $expectedSchema = 'vert_'.$verticalSlug;
                    foreach ($targetSchemas as $schemaName) {
                        if ($schemaName !== $expectedSchema) {
                            $violations[] = "Vertical migration '{$id}' may only target '{$expectedSchema}', got '{$schemaName}'.";
                        }
                    }
                }
            }

            try {
                $sources = self::migrationSources($entry);
                foreach ($sources as $source => $sha) {
                    if (isset($seenPaths[$source])) {
                        $violations[] = "Duplicate migration path '{$source}'.";
                    }
                    $seenPaths[$source] = true;
                    $fullPath = rtrim($workspaceRoot, '/').'/'.$source;
                    if (!is_file($fullPath)) {
                        $violations[] = "Missing migration file on disk: '{$source}'.";
                    } elseif (hash_file('sha256', $fullPath) !== $sha) {
                        $violations[] = "Checksum drift for '{$label}' ({$source}): manifest={$sha}.";
                    }
                }
            } catch (InvalidArgumentException $failure) {
                $violations[] = $failure->getMessage();
            }

            if (!is_array($targetSchemas) || !array_is_list($targetSchemas) || $targetSchemas === []) {
                $violations[] = "target_schemas must be a non-empty list at '{$id}'.";
            } else {
                $seenTargetSchemas = [];
                $allowed = is_string($cell) ? ($cellOwnedSchemas[$cell] ?? []) : [];
                foreach ($targetSchemas as $schemaName) {
                    if (!is_string($schemaName) || preg_match(self::SCHEMA_IDENT_PATTERN, $schemaName) !== 1) {
                        $violations[] = "Invalid target schema identifier at '{$id}'.";
                    } else {
                        if (isset($seenTargetSchemas[$schemaName])) {
                            $violations[] = "Duplicate target schema '{$schemaName}' at '{$id}'.";
                        }
                        $seenTargetSchemas[$schemaName] = true;
                        if ($allowed !== [] && !in_array($schemaName, $allowed, true)) {
                            $violations[] = "Schema ownership violation at '{$id}': '{$schemaName}' is not owned by cell '{$cell}'.";
                        }
                    }
                }
            }

            if (!is_string($ddlPhase) || !in_array($ddlPhase, self::VALID_DDL_PHASES, true)) {
                $violations[] = "Invalid ddl_phase at '{$id}'.";
            }
            if (!is_bool($transactional)) {
                $violations[] = "transactional must be boolean at '{$id}'.";
            }
            if (!is_int($lockMs) || $lockMs < 100 || $lockMs > 5000) {
                $violations[] = "max_lock_timeout_ms out of [100..5000] at '{$id}'.";
            }
            if (!is_int($stmtMs) || $stmtMs < 1000 || $stmtMs > 300000) {
                $violations[] = "max_statement_timeout_ms out of [1000..300000] at '{$id}'.";
            }
            if (!is_array($dependsOn) || !array_is_list($dependsOn)) {
                $violations[] = "depends_on must be a list at '{$id}'.";
            } else {
                $seenDeps = [];
                foreach ($dependsOn as $depItem) {
                    if (!is_string($depItem) || preg_match(self::MIGRATION_ID_PATTERN, $depItem) !== 1) {
                        $violations[] = "Invalid depends_on entry at '{$label}'.";
                        continue;
                    }
                    if (isset($seenDeps[$depItem])) {
                        $violations[] = "Duplicate dependency '{$depItem}' in depends_on at '{$label}'.";
                    }
                    $seenDeps[$depItem] = true;
                }
            }
        }

        // Validate DAG dependency edges: every dep must exist and satisfy seq(dep) < seq(curr).
        foreach ($migrations as $entry) {
            if (!is_array($entry) || !is_string($entry['migration_id'] ?? null) || !is_int($entry['seq'] ?? null)) {
                continue;
            }
            $currId = $entry['migration_id'];
            $currSeq = $entry['seq'];
            foreach ($entry['depends_on'] ?? [] as $depId) {
                if (!is_string($depId) || !isset($seqById[$depId])) {
                    $violations[] = "Unknown dependency '{$depId}' referenced by '{$currId}'.";
                    continue;
                }
                if ($seqById[$depId] >= $currSeq) {
                    $violations[] = "DAG ordering violation: '{$currId}' (seq {$currSeq}) depends on '{$depId}' (seq {$seqById[$depId]}).";
                }
            }
        }

        if ($checkDiskBijection) {
            $diskFiles = $this->discoverTenantMigrationFiles($workspaceRoot);
            $manifestPaths = array_keys($seenPaths);
            sort($manifestPaths, SORT_STRING);

            foreach (array_diff($diskFiles, $manifestPaths) as $unregistered) {
                $violations[] = "Unregistered tenant migration file on disk: '{$unregistered}'.";
            }
            foreach (array_diff($manifestPaths, $diskFiles) as $missing) {
                $violations[] = "Manifest migration missing from disk: '{$missing}'.";
            }
        }

        if ($violations !== []) {
            throw new InvalidArgumentException(
                "Tenant migrations manifest validation failed:\n- ".implode("\n- ", $violations),
            );
        }

        return $manifest;
    }

    /** Returns the immutable source path of the first revision. */
    public static function originalPath(string $path): string
    {
        return (string) preg_replace('~/revisions/v[1-9][0-9]*(/[^/]+)$~D', '$1', $path);
    }

    /**
     * A DAG entry keeps its identity and sequence. Its current path is the only executable
     * source. Earlier digests must match immutable files of the same migration on disk.
     *
     * @param array<string, mixed> $entry
     * @return array<string, string> paths in revision order, including the active source
     */
    public static function migrationSources(array $entry): array
    {
        $path = $entry['path'] ?? null;
        if (!is_string($path) || $path === '') {
            throw new InvalidArgumentException('Missing path at migration.');
        }
        $original = self::originalPath($path);
        if (str_starts_with($original, 'apps/central/')) {
            throw new InvalidArgumentException("Control-plane migration '{$original}' is forbidden in tenant-migrations.json.");
        }
        if (preg_match('~(?:^|/)(?:vendor|\.private-vendor|\.private)(?:/|$)~', $original) === 1) {
            throw new InvalidArgumentException("Vendor migration '{$original}' violates S21.");
        }
        if (preg_match(self::PATH_ALLOWLIST_PATTERN, $original) !== 1) {
            throw new InvalidArgumentException("Migration path '{$path}' is outside the tenant migration allowlist.");
        }
        $previous = $entry['previous_checksums_sha256'] ?? [];
        if (!is_array($previous) || !array_is_list($previous)
            || ($previous === [] && array_key_exists('previous_checksums_sha256', $entry))) {
            throw new InvalidArgumentException("Invalid previous_checksums_sha256 for '{$path}'.");
        }
        $sources = [];
        foreach ([...$previous, $entry['checksum_sha256'] ?? null] as $i => $digest) {
            if (!is_string($digest) || preg_match(self::SHA256_PATTERN, $digest) !== 1 || in_array($digest, $sources, true)) {
                throw new InvalidArgumentException("Invalid or duplicate checksum_sha256 for '{$path}'.");
            }
            $source = $i === 0 ? $original : dirname($original).'/revisions/v'.($i + 1).'/'.basename($original);
            $sources[$source] = $digest;
        }
        if (array_key_last($sources) !== $path) {
            throw new InvalidArgumentException("Active migration path '{$path}' does not match its revision history.");
        }

        return $sources;
    }

    /**
     * Discovers all tenant migration files on disk across tenant apps, verticals, and chassis outbox.
     * Strictly excludes `apps/central/database/migrations/*` (Control Plane).
     *
     * @return list<string>
     */
    public function discoverTenantMigrationFiles(string $workspaceRoot): array
    {
        $root = rtrim($workspaceRoot, '/');
        $patterns = [
            $root.'/apps/crm/database/migrations/*.php',
            $root.'/apps/crm/database/migrations/mod/*.php',
            $root.'/apps/crm/database/migrations/integration/*.php',
            $root.'/apps/files/database/migrations/*.php',
            $root.'/apps/messenger/database/migrations/*.php',
            $root.'/apps/feed/database/migrations/*.php',
            $root.'/apps/ai/database/migrations/*.php',
            $root.'/modules/crm/*/src/Infrastructure/Migrations/*.php',
            $root.'/modules/verticals/*/database/migrations/*.php',
            $root.'/modules/verticals/*/migrations/vert-*/*.php',
            $root.'/packages/outbox/database/migrations/*.php',
        ];

        $revisionPatterns = array_map(static fn (string $pattern): string => dirname($pattern).'/revisions/*/*.php', $patterns);
        $found = [];
        foreach ([...$patterns, ...$revisionPatterns] as $pattern) {
            $matches = glob($pattern);
            if (!is_array($matches)) {
                continue;
            }
            foreach ($matches as $absolute) {
                $relative = ltrim(substr($absolute, strlen($root)), '/');
                $found[] = $relative;
            }
        }

        $found = array_values(array_unique($found));
        sort($found, SORT_STRING);

        return $found;
    }

    /**
     * Resolves the PG 19 contour prefix (`crm_core`, `office_files`, `messenger`, `feed`, `ai_gateway`) for a manifest cell.
     *
     * @param  array<string, mixed>  $manifest
     */
    public function contourForCell(array $manifest, string $cell): string
    {
        $contours = $manifest['role_contours'] ?? [];
        if (is_array($contours)) {
            foreach ($contours as $contourName => $spec) {
                if (is_array($spec) && in_array($cell, $spec['cells'] ?? [], true)) {
                    return (string) $contourName;
                }
            }
        }

        throw new InvalidArgumentException("No role contour registered for tenant cell '{$cell}'.");
    }

    /**
     * @param  list<string>  $violations
     * @return array{0: array<string, string>, 1: array<string, list<string>>}
     */
    private function validateRoleContours(mixed $contours, array &$violations): array
    {
        $cellToContour = [];
        $cellOwnedSchemas = [];
        $schemaOwnerContour = [];

        if (!is_array($contours)) {
            $violations[] = 'role_contours must be an object.';

            return [$cellToContour, $cellOwnedSchemas];
        }

        foreach (array_diff(array_keys($contours), self::CANONICAL_CONTOURS) as $extraContour) {
            $violations[] = "Unexpected role contour '{$extraContour}'.";
        }

        foreach (self::CANONICAL_CONTOURS as $contour) {
            $spec = $contours[$contour] ?? null;
            if (!is_array($spec)) {
                $violations[] = "Missing role contour '{$contour}'.";
                continue;
            }
            $allowedContourKeys = ['cells', 'owner', 'migrator', 'maintenance', 'runtime', 'worker', 'owned_schemas'];
            foreach (array_diff(array_keys($spec), $allowedContourKeys) as $extraKey) {
                $violations[] = "Unexpected property '{$extraKey}' in role contour '{$contour}'.";
            }
            $expectedRoles = [
                'owner' => $contour.'_owner',
                'migrator' => $contour.'_migrator',
                'maintenance' => $contour.'_maintenance',
                'runtime' => $contour.'_runtime',
                'worker' => $contour.'_worker',
            ];
            foreach ($expectedRoles as $key => $expectedRole) {
                if (($spec[$key] ?? null) !== $expectedRole) {
                    $violations[] = "Contour '{$contour}.{$key}' must equal '{$expectedRole}'.";
                }
            }

            $ownedSchemas = $spec['owned_schemas'] ?? [];
            if (!is_array($ownedSchemas) || !array_is_list($ownedSchemas) || $ownedSchemas === []) {
                $violations[] = "Contour '{$contour}' must declare non-empty owned_schemas.";
                continue;
            }
            $seenContourSchemas = [];
            foreach ($ownedSchemas as $schemaName) {
                if (!is_string($schemaName) || preg_match(self::SCHEMA_IDENT_PATTERN, $schemaName) !== 1) {
                    $violations[] = "Invalid owned_schemas entry in contour '{$contour}'.";
                    continue;
                }
                if (isset($seenContourSchemas[$schemaName])) {
                    $violations[] = "Duplicate owned_schemas entry '{$schemaName}' in contour '{$contour}'.";
                }
                $seenContourSchemas[$schemaName] = true;
                if (isset($schemaOwnerContour[$schemaName]) && $schemaOwnerContour[$schemaName] !== $contour) {
                    $violations[] = "Schema '{$schemaName}' cannot be owned by both '{$schemaOwnerContour[$schemaName]}' and '{$contour}'.";
                }
                $schemaOwnerContour[$schemaName] = $contour;
            }

            $cells = $spec['cells'] ?? null;
            if (!is_array($cells) || !array_is_list($cells) || $cells === []) {
                $violations[] = "Contour '{$contour}' must declare non-empty cells.";
                continue;
            }
            $seenContourCells = [];
            foreach ($cells as $cell) {
                if (!is_string($cell) || !in_array($cell, ['meta', 'crm', 'files', 'messenger', 'feed', 'ai', 'vertical'], true)) {
                    $violations[] = "Invalid cell in contour '{$contour}'.";
                    continue;
                }
                if (isset($seenContourCells[$cell])) {
                    $violations[] = "Duplicate cell '{$cell}' in contour '{$contour}'.";
                }
                $seenContourCells[$cell] = true;
                if (isset($cellToContour[$cell]) && $cellToContour[$cell] !== $contour) {
                    $violations[] = "Cell '{$cell}' cannot belong to multiple role contours.";
                }
                $cellToContour[$cell] = $contour;
                $cellOwnedSchemas[$cell] = array_values(array_map('strval', $ownedSchemas));
            }
        }

        return [$cellToContour, $cellOwnedSchemas];
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @param  list<string>  $violations
     */
    private function validateAgainstJsonSchema(array $manifest, string $workspaceRoot, array &$violations): void
    {
        if (!class_exists(\Opis\JsonSchema\Validator::class)) {
            return;
        }

        $schemaPath = rtrim($workspaceRoot, '/').'/architecture/schemas/tenant-migrations.schema.json';
        if (!is_file($schemaPath)) {
            $fallback = dirname(__DIR__, 6).'/architecture/schemas/tenant-migrations.schema.json';
            if (!is_file($fallback)) {
                return;
            }
            $schemaPath = $fallback;
        }

        $schemaRaw = file_get_contents($schemaPath);
        if (!is_string($schemaRaw)) {
            return;
        }

        $encoded = json_encode($manifest, JSON_THROW_ON_ERROR);
        $decoded = json_decode($encoded, false, 512, JSON_THROW_ON_ERROR);
        $result = (new \Opis\JsonSchema\Validator())->validate($decoded, $schemaRaw);
        if (!$result->isValid()) {
            $error = $result->error();
            $message = 'JSON Schema validation failed against tenant-migrations.schema.json.';
            if ($error !== null && class_exists(\Opis\JsonSchema\Errors\ErrorFormatter::class)) {
                $formatted = (new \Opis\JsonSchema\Errors\ErrorFormatter())->format($error, false);
                $message .= ' '.json_encode($formatted, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            }
            $violations[] = $message;
        }
    }
}
