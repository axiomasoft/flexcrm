<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Verticals;

use FlexCMS\Kernel\Database\FlexTenantMigration;
use FlexCMS\Kernel\Database\RlsPolicyBuilder;
use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCMS\Runtime\Operations\ManifestCompiler;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\PostgresConnection;
use PDO;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionMethod;
use SplFileInfo;

/**
 * Reusable verification suite enforcing the 6 platform vertical compliance invariants
 * (`E9.1` §3 Step 5.3, `domains/08` §4 #1–#6) with strictly zero skipped tests:
 *  1. `ManifestSchemaV2`: validates `app-manifest.v2.json`, `owner_bypass_forbidden === true`, dot-free MCP names <= 64 chars.
 *  2. `ZeroRuntimeDdl`: verifies zero runtime DDL statements in vertical runtime sources and zero `CREATE` DB privilege on the runtime role.
 *  3. `FourPlusFourInitPlanRls`: verifies 4 PERMISSIVE + 4 RESTRICTIVE `InitPlan` `FORCE RLS` policies.
 *  4. `ZeroCrossSchemaFkAndZeroFloat`: verifies zero cross-schema foreign keys, zero floating-point/money SQL columns, and zero `float` in domain calculations.
 *  5. `OwnerWithoutAppSeatDenied`: verifies an account owner without a personal `AppSeat` receives `403 entitlements.app_seat_required`.
 *  6. `DeptracAndStaticIsolation`: verifies zero host/vendor class inheritance and zero sibling-vertical imports.
 *
 * Strictly product-neutral (`S17`).
 */
abstract class VerticalComplianceSuite extends TestCase
{
    abstract protected function verticalSlug(): string;

    abstract protected function verticalManifestPath(): string;

    abstract protected function verticalSourceDirectory(): string;

    /**
     * Executes an app entry attempt as an account owner lacking a personal seat assignment,
     * returning the resulting HTTP status code (or throwing `DomainProblem` with `403 entitlements.app_seat_required`).
     */
    abstract protected function attemptAppEntryAsOwnerWithoutPersonalSeat(): int;

    protected function manifestSchemaPath(): string
    {
        return dirname(__DIR__, 5).'/contracts/_shared/app-manifest.v2.schema.json';
    }

    protected function gucPrefix(): string
    {
        return 'tenant';
    }

    protected function scopeGucNoun(): string
    {
        return 'scope';
    }

    protected function runtimeRoleName(): string
    {
        return 'tenant_runtime';
    }

    /**
     * Optional offline migration directory for SQL static inspection.
     */
    protected function verticalMigrationDirectory(): ?string
    {
        return null;
    }

    /**
     * Built-in PHP base classes permitted as `extends` targets in vertical source files.
     *
     * @return list<string>
     */
    protected function allowedExternalParentClasses(): array
    {
        return [
            'stdClass',
            'Exception',
            'RuntimeException',
            'LogicException',
            'InvalidArgumentException',
            'DomainException',
            'OverflowException',
            'UnderflowException',
            'OutOfBoundsException',
            'UnexpectedValueException',
        ];
    }

    /**
     * Optional additional forbidden parent namespace prefixes for subclass customization.
     *
     * @return list<string>
     */
    protected function forbiddenParentNamespacePrefixes(): array
    {
        return [];
    }

    /**
     * Optional live PostgreSQL 19 PDO handle when running in integration mode.
     */
    protected function activePdo(): ?PDO
    {
        return null;
    }

    /**
     * Optional Laravel `ConnectionInterface` for `RlsPolicyBuilder` DDL generation.
     */
    protected function rlsConnection(): ?ConnectionInterface
    {
        return null;
    }

    final public function testCompliance01ManifestSchemaV2(): void
    {
        $manifestPath = $this->verticalManifestPath();
        self::assertFileExists($manifestPath, 'Vertical app-manifest.v2.json must exist.');

        $schemaPath = $this->manifestSchemaPath();
        self::assertFileExists($schemaPath, 'Canonical app-manifest.v2.schema.json must exist.');

        $rawManifest = (string) file_get_contents($manifestPath);
        $rawSchema = (string) file_get_contents($schemaPath);

        $compiler = new ManifestCompiler();
        $validated = $compiler->validateAppManifestV2($rawManifest, $rawSchema);

        self::assertSame('2.0', $validated['manifest_schema_version']);
        self::assertSame($this->verticalSlug(), $validated['slug']);
        self::assertIsArray($validated['licensing']);
        self::assertTrue($validated['licensing']['owner_bypass_forbidden']);

        if ($validated['delivery_tier'] === 'native_vertical') {
            self::assertIsArray($validated['database']);
            self::assertSame('vert_'.$this->verticalSlug(), $validated['database']['schema_name']);
            self::assertSame('enable_force_rls_4_permissive_4_restrictive', $validated['database']['rls_posture']);
            self::assertTrue($validated['database']['zero_runtime_ddl']);
            self::assertIsArray($validated['php_entrypoints']);
            self::assertTrue($validated['php_entrypoints']['composition_over_inheritance']);
        }

        $ops = is_array($validated['operations'] ?? null) ? $validated['operations'] : [];
        $tools = is_array($ops['mcp_tools'] ?? null) ? $ops['mcp_tools'] : [];
        foreach ($tools as $tool) {
            self::assertIsArray($tool);
            $rawName = $tool['name'] ?? null;
            self::assertIsString($rawName, 'MCP tool name must be a string.');
            $name = $rawName;
            self::assertDoesNotMatchRegularExpression('/\./', $name, 'MCP tool names must not contain dots.');
            self::assertLessThanOrEqual(64, strlen($name), 'MCP tool names must be <= 64 chars.');
            self::assertMatchesRegularExpression('/\A(?!mcp__)[a-z][a-z0-9_]{2,63}\z/', $name);
        }
    }

    final public function testCompliance02ZeroRuntimeDdl(): void
    {
        $srcDir = $this->verticalSourceDirectory();
        self::assertDirectoryExists($srcDir);

        $phpFiles = $this->collectFilesByExtension($srcDir, ['php']);
        self::assertNotEmpty($phpFiles, 'Vertical source directory must contain PHP source files.');

        $ddlPattern = '/\b(?:CREATE\s+(?:TABLE|SCHEMA|INDEX|TYPE|FUNCTION|TRIGGER)|ALTER\s+(?:TABLE|SCHEMA)|DROP\s+(?:TABLE|SCHEMA|INDEX)|TRUNCATE\s+TABLE)\b|Schema::(?:create|table|drop|dropIfExists)\s*\(/i';

        foreach ($phpFiles as $file) {
            $norm = str_replace('\\', '/', $file);
            if (str_contains($norm, '/migrations/') || str_contains($norm, '/Migrations/')) {
                continue;
            }
            $source = (string) file_get_contents($file);
            self::assertDoesNotMatchRegularExpression(
                $ddlPattern,
                $source,
                sprintf('Runtime DDL statement detected in vertical runtime file "%s".', $norm),
            );
        }

        $pdo = $this->activePdo();
        if ($pdo !== null) {
            $stmt = $pdo->prepare('SELECT pg_catalog.has_database_privilege(?, pg_catalog.current_database(), \'CREATE\') AS can_create_schema');
            self::assertNotFalse($stmt);
            $stmt->execute([$this->runtimeRoleName()]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            self::assertIsArray($row);
            self::assertContains($row['can_create_schema'], [false, 0, '0', 'f'], 'Runtime DB role must not hold CREATE privilege on tenant database.');
        }
    }

    final public function testCompliance03FourPlusFourInitPlanRls(): void
    {
        $conn = $this->rlsConnection();
        if ($conn !== null) {
            $schema = 'vert_'.$this->verticalSlug();
            $builder = new RlsPolicyBuilder($conn, $schema);
            $statements = $builder->applyVerticalPolicies(
                schema: $schema,
                table: 'sample_records',
                verticalSlug: $this->verticalSlug(),
                runtimeRole: $this->runtimeRoleName(),
                gucPrefix: $this->gucPrefix(),
                scopeGucNoun: $this->scopeGucNoun(),
                execute: false,
            );

            $permissive = array_values(array_filter($statements, static fn (string $s): bool => str_contains($s, 'AS PERMISSIVE')));
            $restrictive = array_values(array_filter($statements, static fn (string $s): bool => str_contains($s, 'AS RESTRICTIVE')));

            self::assertCount(4, $permissive, 'Expected exactly 4 PERMISSIVE RLS policies.');
            self::assertCount(4, $restrictive, 'Expected exactly 4 RESTRICTIVE RLS policies.');
            foreach ([...$permissive, ...$restrictive] as $policySql) {
                self::assertStringContainsString('(SELECT ', $policySql, 'Every vertical RLS policy must use an InitPlan subselect.');
            }
        }

        $pdo = $this->activePdo();
        if ($pdo !== null) {
            $schema = 'vert_'.$this->verticalSlug();
            $tablesStmt = $pdo->prepare(<<<'SQL'
                SELECT c.relname, c.relrowsecurity, c.relforcerowsecurity
                  FROM pg_catalog.pg_class c
                  JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                 WHERE n.nspname = ? AND c.relkind = 'r'
                SQL);
            self::assertNotFalse($tablesStmt);
            $tablesStmt->execute([$schema]);
            /** @var list<array<string, mixed>> $tables */
            $tables = $tablesStmt->fetchAll(PDO::FETCH_ASSOC);
            self::assertNotEmpty($tables, sprintf('Expected at least one table in vertical schema "%s".', $schema));

            foreach ($tables as $tbl) {
                $rawTableName = $tbl['relname'] ?? null;
                self::assertIsString($rawTableName, "Table name in {$schema} must be a string.");
                $tableName = $rawTableName;
                self::assertContains($tbl['relrowsecurity'], [true, 1, '1', 't'], "RLS must be enabled on {$schema}.{$tableName}.");
                self::assertContains($tbl['relforcerowsecurity'], [true, 1, '1', 't'], "FORCE RLS must be enabled on {$schema}.{$tableName}.");

                $polStmt = $pdo->prepare(<<<'SQL'
                    SELECT permissive, cmd, qual, with_check
                      FROM pg_catalog.pg_policies
                     WHERE schemaname = ? AND tablename = ?
                    SQL);
                self::assertNotFalse($polStmt);
                $polStmt->execute([$schema, $tableName]);
                /** @var list<array<string, mixed>> $policies */
                $policies = $polStmt->fetchAll(PDO::FETCH_ASSOC);

                $perm = array_values(array_filter($policies, static fn (array $p): bool => ($p['permissive'] ?? '') === 'PERMISSIVE' && ($p['cmd'] ?? '') !== 'ALL'));
                $rest = array_values(array_filter($policies, static fn (array $p): bool => ($p['permissive'] ?? '') === 'RESTRICTIVE'));

                self::assertCount(4, $perm, "Expected 4 PERMISSIVE policies on {$schema}.{$tableName}.");
                self::assertCount(4, $rest, "Expected 4 RESTRICTIVE policies on {$schema}.{$tableName}.");

                foreach ([...$perm, ...$rest] as $pol) {
                    $qual = is_string($pol['qual'] ?? null) ? $pol['qual'] : '';
                    $withCheck = is_string($pol['with_check'] ?? null) ? $pol['with_check'] : '';
                    $expr = trim($qual.' '.$withCheck);
                    self::assertNotSame('', $expr, "Policy expression missing on {$schema}.{$tableName}.");
                    self::assertMatchesRegularExpression(
                        '/(?:SELECT\b|InitPlan)/i',
                        $expr,
                        "Every vertical RLS policy on {$schema}.{$tableName} must use an InitPlan subselect.",
                    );
                }

                $explainStmt = $pdo->query(sprintf('EXPLAIN (FORMAT JSON) SELECT 1 FROM "%s"."%s"', $schema, $tableName));
                self::assertNotFalse($explainStmt);
                $explainJson = (string) $explainStmt->fetchColumn();
                self::assertStringContainsString('InitPlan', $explainJson, "EXPLAIN on {$schema}.{$tableName} must show InitPlan.");
            }

            return;
        }

        // Offline static/migration verification (fail closed — never pass on is_dir() alone!)
        $migDir = $this->verticalMigrationDirectory();
        self::assertNotNull($migDir, 'VerticalComplianceSuite requires either activePdo() or verticalMigrationDirectory() for 4+4 InitPlan FORCE RLS verification.');
        self::assertDirectoryExists($migDir, sprintf('Vertical migration directory "%s" must exist.', $migDir));

        $migFiles = $this->collectFilesByExtension($migDir, ['php', 'sql']);
        self::assertNotEmpty($migFiles, sprintf('Vertical migration directory "%s" must contain migration files.', $migDir));

        $schema = 'vert_'.$this->verticalSlug();
        $connection = new PostgresConnection(static fn (): never => self::fail('Migration preview opened a database connection.'));
        $rls = new RlsPolicyBuilder($connection, $schema);
        $ddl = [];
        foreach ($migFiles as $migFile) {
            if (strtolower(pathinfo($migFile, PATHINFO_EXTENSION)) === 'sql') {
                $ddl[] = (string) file_get_contents($migFile);
                continue;
            }

            $migration = require $migFile;
            self::assertInstanceOf(FlexTenantMigration::class, $migration, $migFile);
            $plan = $connection->pretend(static function () use ($migration, $connection, $rls): void {
                (new ReflectionMethod($migration, 'upTenant'))->invoke($migration, $connection, $rls);
            });
            $ddl[] = implode("\n", array_column($plan, 'query'));
        }

        $sql = implode("\n", $ddl);
        $schemaPattern = '(?:"?'.preg_quote($schema, '/').'"?\.)?';
        preg_match_all('/\bCREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?'.$schemaPattern.'"?([a-z_][a-z0-9_]*)"?\s*\(/i', $sql, $tables);
        self::assertNotEmpty($tables[1], sprintf('Expected at least one vertical table in "%s" migrations.', $schema));
        foreach (array_unique($tables[1]) as $name) {
            $table = $schemaPattern.'"?'.preg_quote($name, '/').'"?';
            foreach (['ENABLE', 'FORCE'] as $setting) {
                self::assertMatchesRegularExpression(
                    '/\bALTER\s+TABLE\s+'.$table.'\s+'.$setting.'\s+ROW\s+LEVEL\s+SECURITY\b/i',
                    $sql,
                    sprintf('Table "%s.%s" must %s RLS.', $schema, $name, $setting),
                );
            }
            foreach (['PERMISSIVE', 'RESTRICTIVE'] as $kind) {
                preg_match_all(
                    '/\bCREATE\s+POLICY\s+[^;\s]+\s+ON\s+'.$table.'\s+AS\s+'.$kind.'\s+FOR\s+(SELECT|INSERT|UPDATE|DELETE)\b[^;]*?\(\s*SELECT\b/i',
                    $sql,
                    $policies,
                );
                $commands = array_map('strtoupper', $policies[1]);
                sort($commands, SORT_STRING);
                self::assertSame(['DELETE', 'INSERT', 'SELECT', 'UPDATE'], $commands, sprintf(
                    'Table "%s.%s" must have four %s InitPlan policies.', $schema, $name, $kind,
                ));
            }
        }
    }

    final public function testCompliance04ZeroCrossSchemaFkAndZeroFloat(): void
    {
        $srcFiles = $this->collectFilesByExtension($this->verticalSourceDirectory(), ['php', 'sql']);
        $migDir = $this->verticalMigrationDirectory();
        $migFiles = $migDir !== null && is_dir($migDir)
            ? $this->collectFilesByExtension($migDir, ['php', 'sql'])
            : [];

        $ownSchema = 'vert_'.$this->verticalSlug();

        foreach ([...$srcFiles, ...$migFiles] as $file) {
            $content = (string) file_get_contents($file);

            if (preg_match_all('/\bREFERENCES\s+([a-z_][a-z0-9_]*)\.[a-z_][a-z0-9_]*/i', $content, $fkMatches) > 0) {
                foreach ($fkMatches[1] as $targetSchema) {
                    self::assertSame(
                        $ownSchema,
                        strtolower($targetSchema),
                        sprintf('Cross-schema FK to "%s" is forbidden in "%s".', $targetSchema, $file),
                    );
                }
            }

            self::assertDoesNotMatchRegularExpression(
                '/\b(?:double\s+precision|float4|float8|money)\b/i',
                $content,
                sprintf('Forbidden floating-point/money SQL column type in "%s".', $file),
            );
        }

        foreach ($srcFiles as $file) {
            if (! str_ends_with($file, '.php')) {
                continue;
            }
            $tokens = token_get_all((string) file_get_contents($file));
            foreach ($tokens as $tok) {
                if (! is_array($tok)) {
                    continue;
                }
                self::assertNotSame(T_DNUMBER, $tok[0], sprintf('Float literal forbidden in "%s" line %d.', $file, $tok[2]));
                self::assertNotSame(T_DOUBLE_CAST, $tok[0], sprintf('Float cast forbidden in "%s" line %d.', $file, $tok[2]));
                if ($tok[0] === T_STRING) {
                    self::assertNotContains(
                        strtolower($tok[1]),
                        ['float', 'floatval', 'doubleval'],
                        sprintf('Float type/function forbidden in "%s" line %d.', $file, $tok[2]),
                    );
                }
            }
        }
    }

    final public function testCompliance05OwnerWithoutAppSeatDenied(): void
    {
        try {
            $status = $this->attemptAppEntryAsOwnerWithoutPersonalSeat();
        } catch (DomainProblem $problem) {
            self::assertSame('entitlements.app_seat_required', $problem->errorCode);
            $status = $problem->httpStatus();
        }

        self::assertSame(
            403,
            $status,
            'Account owner without a personal AppSeat must be denied entry with HTTP 403.',
        );
    }

    final public function testCompliance06DeptracAndStaticIsolation(): void
    {
        $phpFiles = $this->collectFilesByExtension($this->verticalSourceDirectory(), ['php']);
        self::assertNotEmpty($phpFiles);

        $expectedSlug = strtolower(str_replace('_', '', $this->verticalSlug()));

        foreach ($phpFiles as $file) {
            $code = (string) file_get_contents($file);
            $tokens = token_get_all($code);
            $count = count($tokens);
            $namespace = '';
            /** @var array<string, string> $useAliases */
            $useAliases = [];

            for ($i = 0; $i < $count; ++$i) {
                $tok = $tokens[$i];
                if (! is_array($tok)) {
                    continue;
                }

                if ($tok[0] === T_NAMESPACE) {
                    $ns = $this->readNextQualified($tokens, $i + 1);
                    if ($ns !== '') {
                        $namespace = $ns;
                    }

                    continue;
                }

                if ($tok[0] === T_USE) {
                    // Skip closure `use ($var)`
                    $j = $i + 1;
                    while ($j < $count && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                        ++$j;
                    }
                    if ($j < $count && $tokens[$j] === '(') {
                        continue;
                    }

                    [$entries, $nextIdx] = $this->readUseEntries($tokens, $i + 1);
                    $i = $nextIdx;
                    foreach ($entries as [$imported, $alias]) {
                        $cleanImport = ltrim($imported, '\\');
                        $useAliases[$alias] = $cleanImport;

                        if (str_contains($cleanImport, '\\Sdk\\Verticals\\')) {
                            continue;
                        }

                        self::assertFalse(
                            str_contains($cleanImport, '\\Modules\\') || str_ends_with($cleanImport, '\\Modules'),
                            sprintf('Vertical file "%s" must not import core module class "%s".', $file, $cleanImport),
                        );

                        if (preg_match('/\\\\Verticals\\\\([A-Za-z0-9_]+)(?:\\\\|\z)/', $cleanImport, $m) === 1) {
                            self::assertSame(
                                $expectedSlug,
                                strtolower(str_replace('_', '', $m[1])),
                                sprintf('Cross-vertical import "%s" is forbidden in "%s".', $cleanImport, $file),
                            );
                        }
                    }

                    continue;
                }

                if ($tok[0] === T_EXTENDS) {
                    [$parents, $nextIdx] = $this->readExtendsTargets($tokens, $i + 1);
                    $i = $nextIdx;
                    $allowedExternal = $this->allowedExternalParentClasses();
                    $forbiddenPrefixes = $this->forbiddenParentNamespacePrefixes();
                    foreach ($parents as $rawParent) {
                        $resolved = $this->resolveFqcn($rawParent, $namespace, $useAliases);
                        self::assertFalse(
                            str_contains($resolved, '\\Modules\\') || str_ends_with($resolved, '\\Modules'),
                            sprintf('Vertical file "%s" must not extend host module class "%s".', $file, $resolved),
                        );
                        foreach ($forbiddenPrefixes as $prefix) {
                            $cleanPrefix = ltrim($prefix, '\\');
                            self::assertFalse(
                                str_starts_with($resolved, $cleanPrefix),
                                sprintf('Vertical file "%s" must not extend forbidden parent "%s".', $file, $resolved),
                            );
                        }
                        if (preg_match('/\\\\Verticals\\\\([A-Za-z0-9_]+)(?:\\\\|\z)/', $resolved, $m) === 1) {
                            self::assertSame(
                                $expectedSlug,
                                strtolower(str_replace('_', '', $m[1])),
                                sprintf('Vertical file "%s" must not extend cross-vertical class "%s".', $file, $resolved),
                            );
                        } elseif (! in_array($resolved, $allowedExternal, true)) {
                            self::fail(sprintf(
                                'Vertical file "%s" must use pure composition and cannot extend external/vendor class "%s".',
                                $file,
                                $resolved,
                            ));
                        }
                    }

                    continue;
                }

                if ($tok[0] === T_NAME_FULLY_QUALIFIED) {
                    $fqcn = ltrim($tok[1], '\\');
                    if (str_contains($fqcn, '\\Sdk\\Verticals\\')) {
                        continue;
                    }
                    self::assertFalse(
                        str_contains($fqcn, '\\Modules\\') || str_ends_with($fqcn, '\\Modules'),
                        sprintf('Vertical file "%s" must not reference core module class "%s".', $file, $fqcn),
                    );
                    if (preg_match('/\\\\Verticals\\\\([A-Za-z0-9_]+)(?:\\\\|\z)/', $fqcn, $m) === 1) {
                        self::assertSame(
                            $expectedSlug,
                            strtolower(str_replace('_', '', $m[1])),
                            sprintf('Cross-vertical FQCN "%s" is forbidden in "%s".', $fqcn, $file),
                        );
                    }
                }
            }
        }
    }

    /**
     * @param list<string|array{0:int,1:string,2:int}> $tokens
     * @return array{0: list<array{0: string, 1: string}>, 1: int}
     */
    private function readUseEntries(array $tokens, int $startIdx): array
    {
        $count = count($tokens);
        $entries = [];
        $prefix = '';
        $inGroup = false;
        $name = '';
        $alias = '';
        $inAlias = false;
        $i = $startIdx;

        for (; $i < $count; ++$i) {
            $t = $tokens[$i];
            if ($t === ';') {
                if ($name !== '') {
                    $fq = $inGroup ? $prefix.$name : $name;
                    $entries[] = [$fq, $alias !== '' ? $alias : $this->lastSegment($fq)];
                }
                break;
            }
            if ($t === '{') {
                $prefix = rtrim($name, '\\').'\\';
                $inGroup = true;
                $name = '';
                $alias = '';
                $inAlias = false;

                continue;
            }
            if ($t === '}') {
                if ($name !== '') {
                    $fq = $prefix.$name;
                    $entries[] = [$fq, $alias !== '' ? $alias : $this->lastSegment($fq)];
                    $name = '';
                    $alias = '';
                    $inAlias = false;
                }

                continue;
            }
            if ($t === ',') {
                if ($name !== '') {
                    $fq = $inGroup ? $prefix.$name : $name;
                    $entries[] = [$fq, $alias !== '' ? $alias : $this->lastSegment($fq)];
                    $name = '';
                    $alias = '';
                    $inAlias = false;
                }

                continue;
            }
            if (! is_array($t)) {
                continue;
            }
            if ($t[0] === T_FUNCTION || $t[0] === T_CONST) {
                if (! $inGroup) {
                    return [[], $i];
                }

                continue;
            }
            if ($t[0] === T_AS) {
                $inAlias = true;

                continue;
            }
            if (in_array($t[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NS_SEPARATOR], true)) {
                if ($inAlias) {
                    $alias .= $t[1];
                } else {
                    $name .= $t[1];
                }
            }
        }

        return [$entries, $i];
    }

    /**
     * @param list<string|array{0:int,1:string,2:int}> $tokens
     * @return array{0: list<string>, 1: int}
     */
    private function readExtendsTargets(array $tokens, int $startIdx): array
    {
        $count = count($tokens);
        $targets = [];
        $current = '';
        $i = $startIdx;

        for (; $i < $count; ++$i) {
            $t = $tokens[$i];
            if ($t === '{' || $t === ';') {
                if ($current !== '') {
                    $targets[] = $current;
                }
                break;
            }
            if ($t === ',') {
                if ($current !== '') {
                    $targets[] = $current;
                    $current = '';
                }

                continue;
            }
            if (is_array($t) && $t[0] === T_IMPLEMENTS) {
                if ($current !== '') {
                    $targets[] = $current;
                }
                break;
            }
            if (is_array($t) && $t[0] === T_WHITESPACE) {
                continue;
            }
            if (is_array($t) && in_array($t[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NS_SEPARATOR], true)) {
                $current .= $t[1];
            }
        }

        return [$targets, $i];
    }

    /**
     * @param array<string, string> $useAliases
     */
    private function resolveFqcn(string $raw, string $namespace, array $useAliases): string
    {
        if ($raw === '') {
            return '';
        }
        if (str_starts_with($raw, '\\')) {
            return ltrim($raw, '\\');
        }
        $segments = explode('\\', $raw);
        $first = $segments[0];
        if (isset($useAliases[$first])) {
            $segments[0] = $useAliases[$first];

            return implode('\\', $segments);
        }

        return $namespace !== '' ? $namespace.'\\'.$raw : $raw;
    }

    private function lastSegment(string $fqcn): string
    {
        $segments = explode('\\', trim($fqcn, '\\'));

        return end($segments);
    }

    /**
     * @param list<string> $extensions
     * @return list<string>
     */
    private function collectFilesByExtension(string $dir, array $extensions): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir));
        /** @var SplFileInfo $item */
        foreach ($iterator as $item) {
            if (! $item->isFile()) {
                continue;
            }
            if (in_array(strtolower($item->getExtension()), $extensions, true)) {
                $files[] = $item->getPathname();
            }
        }
        sort($files, SORT_STRING);

        return $files;
    }

    /**
     * @param list<string|array{0:int,1:string,2:int}> $tokens
     */
    private function readNextQualified(array $tokens, int $start): string
    {
        $count = count($tokens);
        $out = '';
        for ($i = $start; $i < $count; ++$i) {
            $t = $tokens[$i];
            if (is_array($t) && $t[0] === T_WHITESPACE) {
                if ($out !== '') {
                    break;
                }

                continue;
            }
            if (is_array($t) && in_array($t[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NS_SEPARATOR], true)) {
                $out .= $t[1];

                continue;
            }
            break;
        }

        return ltrim($out, '\\');
    }
}
