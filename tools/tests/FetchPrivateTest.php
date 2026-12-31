<?php

declare(strict_types=1);

namespace Tests\Phase01;

use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\TestCase;

final class FetchPrivateTest extends TestCase
{
    private string $repoRoot;
    private string $fetchPrivateBin;
    private string $tmpDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repoRoot = dirname(__DIR__, 2);
        $this->fetchPrivateBin = $this->repoRoot . '/tools/bin/fetch-private';
        $this->tmpDir = sys_get_temp_dir() . '/flexcrm-p11-test-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->rmRf($this->tmpDir);
        parent::tearDown();
    }

    public function testFailsOnPathTraversalInSubdir(): void
    {
        $source = $this->createFixtureGitRepo('pkg-one', 'axiomasoft/pkg-one');
        $manifestPath = $this->writeFixtureManifest([
            [
                'id' => 'pkg-one',
                'local_path' => $source['dir'],
                'url' => 'https://example.invalid/pkg-one.git',
                'commit' => $source['commit'],
                'consumers' => ['crm'],
                'artifact_kind' => 'composer',
                'options' => ['reference' => 'config', 'versions' => ['axiomasoft/pkg-one' => '1.0.0']],
                'packages' => [[
                    'name' => 'axiomasoft/pkg-one',
                    'subdir' => '../escape',
                    'version' => '1.0.0',
                    'consumers' => ['crm'],
                ]],
            ],
        ]);

        $target = $this->tmpDir . '/vendor-target';
        $res = $this->runFetchPrivate(['--manifest=' . $manifestPath, '--target=' . $target]);
        $this->assertNotSame(0, $res['code'], 'Expected path traversal subdir to fail closed.');
        $this->assertStringContainsString('Path traversal', $res['stderr']);
    }

    public function testCheckFailsOnSymlinkEscape(): void
    {
        $source = $this->createFixtureGitRepo('pkg-sym', 'axiomasoft/pkg-sym');
        $manifestPath = $this->writeFixtureManifest([
            [
                'id' => 'pkg-sym',
                'local_path' => $source['dir'],
                'url' => 'https://example.invalid/pkg-sym.git',
                'commit' => $source['commit'],
                'consumers' => ['crm'],
                'artifact_kind' => 'composer',
                'options' => ['reference' => 'config', 'versions' => ['axiomasoft/pkg-sym' => '1.0.0']],
                'packages' => [[
                    'name' => 'axiomasoft/pkg-sym',
                    'subdir' => 'packages/core',
                    'version' => '1.0.0',
                    'consumers' => ['crm'],
                ]],
            ],
        ]);

        $target = $this->tmpDir . '/vendor-sym';
        $ok = $this->runFetchPrivate(['--manifest=' . $manifestPath, '--target=' . $target]);
        $this->assertSame(0, $ok['code'], $ok['stderr']);

        // Plant a symlink escaping outside the target checkout
        $outsideDir = $this->tmpDir . '/outside-escape';
        mkdir($outsideDir, 0775, true);
        $escapeLink = $target . '/pkg-sym/packages/escape-link';
        symlink($outsideDir, $escapeLink);

        $res = $this->runFetchPrivate(['--manifest=' . $manifestPath, '--target=' . $target, '--check']);
        $this->assertNotSame(0, $res['code'], 'Expected symlink escape to fail --check.');
        $this->assertStringContainsString('Symlink escape', $res['stderr']);
        unlink($escapeLink);

        $gitDir = $target . '/pkg-sym/.git';
        $outsideGitDir = $outsideDir . '/git';
        $this->assertTrue(rename($gitDir, $outsideGitDir));
        $this->assertTrue(symlink($outsideGitDir, $gitDir));

        $args = ['--manifest=' . $manifestPath, '--target=' . $target];
        foreach ([$args, [...$args, '--check']] as $commandArgs) {
            $res = $this->runFetchPrivate($commandArgs);
            $this->assertNotSame(0, $res['code']);
            $this->assertStringContainsString('Symlink escape', $res['stderr']);
            $this->assertStringContainsString('Git metadata for pkg-sym', $res['stderr']);
        }
    }

    public function testFailsOnMissingCommitShaWithoutRemoteFallback(): void
    {
        $source = $this->createFixtureGitRepo('pkg-nocommit', 'axiomasoft/pkg-nocommit');
        $manifestPath = $this->writeFixtureManifest([
            [
                'id' => 'pkg-nocommit',
                'local_path' => $source['dir'],
                'url' => 'https://example.invalid/pkg-nocommit.git',
                'commit' => '',
                'consumers' => ['crm'],
                'artifact_kind' => 'composer',
                'options' => ['reference' => 'config', 'versions' => ['axiomasoft/pkg-nocommit' => '1.0.0']],
                'packages' => [[
                    'name' => 'axiomasoft/pkg-nocommit',
                    'subdir' => 'packages/core',
                    'version' => '1.0.0',
                    'consumers' => ['crm'],
                ]],
            ],
        ]);

        $target = $this->tmpDir . '/vendor-nocommit';
        $res = $this->runFetchPrivate(['--manifest=' . $manifestPath, '--target=' . $target]);
        $this->assertNotSame(0, $res['code'], 'Expected missing commit SHA without --allow-remote-fallback to fail.');
        $this->assertStringContainsString('--allow-remote-fallback', $res['stderr']);

        // Also verify unreachable 40-hex commit SHA fails without --allow-remote-fallback
        $missingShaManifest = $this->writeFixtureManifest([
            [
                'id' => 'pkg-nocommit',
                'local_path' => $source['dir'],
                'url' => 'https://example.invalid/pkg-nocommit.git',
                'commit' => str_repeat('a', 40),
                'consumers' => ['crm'],
                'artifact_kind' => 'composer',
                'options' => ['reference' => 'config', 'versions' => ['axiomasoft/pkg-nocommit' => '1.0.0']],
                'packages' => [[
                    'name' => 'axiomasoft/pkg-nocommit',
                    'subdir' => 'packages/core',
                    'version' => '1.0.0',
                    'consumers' => ['crm'],
                ]],
            ],
        ]);
        $res2 = $this->runFetchPrivate(['--manifest=' . $missingShaManifest, '--target=' . $target]);
        $this->assertNotSame(0, $res2['code'], 'Expected missing local commit SHA without --allow-remote-fallback to fail.');
        $this->assertStringContainsString('--allow-remote-fallback', $res2['stderr']);
    }

    public function testFailsOnDirtyLocalRepoUnderStrictCleanSource(): void
    {
        $source = $this->createFixtureGitRepo('pkg-dirty', 'axiomasoft/pkg-dirty');
        file_put_contents($source['dir'] . '/UNTRACKED.txt', "dirty\n");

        $manifestPath = $this->writeFixtureManifest([
            [
                'id' => 'pkg-dirty',
                'local_path' => $source['dir'],
                'url' => 'https://example.invalid/pkg-dirty.git',
                'commit' => $source['commit'],
                'consumers' => ['crm'],
                'artifact_kind' => 'composer',
                'options' => ['reference' => 'config', 'versions' => ['axiomasoft/pkg-dirty' => '1.0.0']],
                'packages' => [[
                    'name' => 'axiomasoft/pkg-dirty',
                    'subdir' => 'packages/core',
                    'version' => '1.0.0',
                    'consumers' => ['crm'],
                ]],
            ],
        ]);

        $target = $this->tmpDir . '/vendor-dirty';
        $res = $this->runFetchPrivate(['--manifest=' . $manifestPath, '--target=' . $target, '--strict-clean-source']);
        $this->assertNotSame(0, $res['code'], 'Expected dirty source repo to fail under --strict-clean-source.');
        $this->assertStringContainsString('--strict-clean-source', $res['stderr']);
    }

    public function testCheckFailsOnHeadMismatchAndDirtyCheckout(): void
    {
        $source = $this->createFixtureGitRepo('pkg-head', 'axiomasoft/pkg-head');
        $manifestPath = $this->writeFixtureManifest([
            [
                'id' => 'pkg-head',
                'local_path' => $source['dir'],
                'url' => 'https://example.invalid/pkg-head.git',
                'commit' => $source['commit'],
                'consumers' => ['crm'],
                'artifact_kind' => 'composer',
                'options' => ['reference' => 'config', 'versions' => ['axiomasoft/pkg-head' => '1.0.0']],
                'packages' => [[
                    'name' => 'axiomasoft/pkg-head',
                    'subdir' => 'packages/core',
                    'version' => '1.0.0',
                    'consumers' => ['crm'],
                ]],
            ],
        ]);

        $target = $this->tmpDir . '/vendor-head';
        $ok = $this->runFetchPrivate(['--manifest=' . $manifestPath, '--target=' . $target]);
        $this->assertSame(0, $ok['code'], $ok['stderr']);

        // Case A: dirty checkout (untracked file)
        file_put_contents($target . '/pkg-head/untracked.tmp', "oops\n");
        $dirtyCheck = $this->runFetchPrivate(['--manifest=' . $manifestPath, '--target=' . $target, '--check']);
        $this->assertNotSame(0, $dirtyCheck['code'], 'Expected dirty checkout to fail --check.');
        $this->assertStringContainsString('dirty', $dirtyCheck['stderr']);
        unlink($target . '/pkg-head/untracked.tmp');

        // Case B: HEAD mismatch
        file_put_contents($target . '/pkg-head/extra.txt', "new commit\n");
        $this->runCmd(['git', '-C', $target . '/pkg-head', 'add', 'extra.txt']);
        $this->runCmd(['git', '-C', $target . '/pkg-head', '-c', 'user.name=Test', '-c', 'user.email=test@example.invalid', 'commit', '-m', 'drift']);
        $headCheck = $this->runFetchPrivate(['--manifest=' . $manifestPath, '--target=' . $target, '--check']);
        $this->assertNotSame(0, $headCheck['code'], 'Expected HEAD mismatch to fail --check.');
        $this->assertStringContainsString('HEAD mismatch', $headCheck['stderr']);
    }

    public function testFetchesPinnedRemoteCommitOutsideCurrentBranches(): void
    {
        $source = $this->createFixtureGitRepo('pkg-detached', 'axiomasoft/pkg-detached');
        $git = ['git', '-C', $source['dir']];
        // Simulate a published review commit left outside the branch after a squash merge.
        $pin = $this->runCmd([...$git, '-c', 'user.name=Test', '-c', 'user.email=test@example.invalid',
            'commit-tree', 'HEAD^{tree}', '-p', 'HEAD', '-m', 'review']);
        self::assertSame(0, $pin['code'], $pin['stderr']);
        $manifest = $this->writeFixtureManifest([[
            'id' => 'pkg-detached',
            'url' => 'file://' . $source['dir'],
            'commit' => trim($pin['stdout']),
            'consumers' => ['crm'],
            'packages' => [['name' => 'axiomasoft/pkg-detached', 'subdir' => 'packages/core']],
        ]]);
        $args = ['--manifest=' . $manifest, '--target=' . $this->tmpDir . '/vendor-pin'];
        $result = $this->runFetchPrivate([...$args, '--allow-remote-fallback']);
        self::assertSame(0, $result['code'], $result['stderr']);
        $verified = $this->runFetchPrivate([...$args, '--check']);
        self::assertSame(0, $verified['code'], $verified['stderr']);
    }

    public function testVerifiesRecordedGitTreeForPinnedCommit(): void
    {
        $source = $this->createFixtureGitRepo('pkg-tree', 'axiomasoft/pkg-tree');
        $tree = $this->runCmd(['git', '-C', $source['dir'], 'rev-parse', 'HEAD^{tree}']);
        self::assertSame(0, $tree['code'], $tree['stderr']);
        $repo = [
            'id' => 'pkg-tree',
            'local_path' => $source['dir'],
            'commit' => $source['commit'],
            'tree_sha256' => trim($tree['stdout']),
            'consumers' => ['crm'],
            'packages' => [['name' => 'axiomasoft/pkg-tree', 'subdir' => 'packages/core']],
        ];
        $target = '--target=' . $this->tmpDir . '/vendor-tree';
        $manifest = '--manifest=' . $this->writeFixtureManifest([$repo]);
        $materialized = $this->runFetchPrivate([$manifest, $target]);
        self::assertSame(0, $materialized['code'], $materialized['stderr']);
        $verified = $this->runFetchPrivate([$manifest, $target, '--check']);
        self::assertSame(0, $verified['code'], $verified['stderr']);

        foreach ([$source['commit'], 'invalid-tree', null] as $wrongTree) {
            $repo['tree_sha256'] = $wrongTree;
            $result = $this->runFetchPrivate([
                '--manifest=' . $this->writeFixtureManifest([$repo]), $target, '--check',
            ]);
            self::assertNotSame(0, $result['code']);
            self::assertStringContainsString('tree_sha256', $result['stderr']);
        }
    }

    public function testFailsOnSubdirPackageNameMismatch(): void
    {
        $source = $this->createFixtureGitRepo('pkg-mismatch', 'axiomasoft/actual-name');
        $manifestPath = $this->writeFixtureManifest([
            [
                'id' => 'pkg-mismatch',
                'local_path' => $source['dir'],
                'url' => 'https://example.invalid/pkg-mismatch.git',
                'commit' => $source['commit'],
                'consumers' => ['crm'],
                'artifact_kind' => 'composer',
                'options' => ['reference' => 'config', 'versions' => ['axiomasoft/expected-name' => '1.0.0']],
                'packages' => [[
                    'name' => 'axiomasoft/expected-name',
                    'subdir' => 'packages/core',
                    'version' => '1.0.0',
                    'consumers' => ['crm'],
                ]],
            ],
        ]);

        $target = $this->tmpDir . '/vendor-mismatch';
        $res = $this->runFetchPrivate(['--manifest=' . $manifestPath, '--target=' . $target]);
        $this->assertNotSame(0, $res['code'], 'Expected (subdir, package_name) mismatch to fail.');
        $this->assertStringContainsString('Package name mismatch', $res['stderr']);
    }

    public function testMonorepoTopologyAndCellManifests(): void
    {
        $this->assertFileDoesNotExist($this->repoRoot . '/artisan', 'Root artisan is forbidden (W1).');
        $this->assertDirectoryDoesNotExist($this->repoRoot . '/app/Modules', 'app/Modules is forbidden (W1).');
        $this->assertDirectoryDoesNotExist($this->repoRoot . '/apps/web-bff', 'apps/web-bff is forbidden (W1).');

        $rootComposer = json_decode((string) file_get_contents($this->repoRoot . '/composer.json'), true);
        $this->assertIsArray($rootComposer);
        $this->assertArrayNotHasKey('laravel/framework', $rootComposer['require'] ?? []);
        $this->assertSame('*', $rootComposer['conflict']['laravel/framework'] ?? null);

        $cells = ['central', 'crm', 'files', 'messenger', 'feed', 'ai'];
        foreach ($cells as $cell) {
            $cellDir = $this->repoRoot . '/apps/' . $cell;
            $this->assertFileExists($cellDir . '/service.json');
            $this->assertFileExists($cellDir . '/composer.json');
            $this->assertFileExists($cellDir . '/composer.lock');
            $this->assertFileExists($cellDir . '/bootstrap/app.php');
            $this->assertFileExists($cellDir . '/bootstrap/providers.php');
            $this->assertFileExists($cellDir . '/artisan');
            $this->assertFileExists($cellDir . '/public/index.php');

            $composer = json_decode((string) file_get_contents($cellDir . '/composer.json'), true);
            $this->assertIsArray($composer);
            $this->assertSame('^8.6', $composer['require']['php'] ?? null);
            $this->assertStringStartsWith('^13.44', (string) ($composer['require']['laravel/framework'] ?? ''));
            $this->assertSame('^1.0', $composer['require']['brick/math'] ?? null);
            $this->assertSame(['*'], $composer['extra']['laravel']['dont-discover'] ?? null);
            $this->assertArrayNotHasKey('axiomasoft/corex', $composer['conflict'] ?? [], "Legacy corex conflict must be removed in {$cell}");

            foreach (array_merge(array_keys($composer['require'] ?? []), array_keys($composer['require-dev'] ?? [])) as $pkg) {
                $this->assertFalse(str_starts_with($pkg, 'axiomasoft/corex'), "Forbidden corex package in {$cell}: {$pkg}");
            }
            foreach (array_merge(array_values($composer['require'] ?? []), array_values($composer['require-dev'] ?? [])) as $ver) {
                $this->assertFalse(str_starts_with((string) $ver, 'dev-'), "Forbidden dev-* constraint in {$cell}: {$ver}");
            }
            foreach ($composer['repositories'] ?? [] as $repo) {
                foreach ($repo['options']['versions'] ?? [] as $pkg => $ver) {
                    $this->assertFalse(str_starts_with((string) $ver, 'dev-'), "Forbidden dev-* version in {$cell} options.versions for {$pkg}");
                }
            }

            $lock = json_decode((string) file_get_contents($cellDir . '/composer.lock'), true);
            $this->assertIsArray($lock);
            foreach (array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? []) as $lockedPkg) {
                $name = (string) ($lockedPkg['name'] ?? '');
                $version = (string) ($lockedPkg['version'] ?? '');
                $this->assertFalse(str_starts_with($name, 'axiomasoft/corex'), "Forbidden corex in {$cell} composer.lock: {$name}");
                $this->assertFalse(str_starts_with($version, 'dev-'), "Forbidden dev-* in {$cell} composer.lock: {$name}@{$version}");
            }

            $bootstrapApp = (string) file_get_contents($cellDir . '/bootstrap/app.php');
            $this->assertTrue(
                str_contains($bootstrapApp, 'Service::configure') || str_contains($bootstrapApp, 'AppBootstrap::create'),
                "Bootstrap in {$cell} must use Service::configure or AppBootstrap::create",
            );
            $runtimeService = (string) file_get_contents($this->repoRoot . '/apps/crm/vendor/flexcms/runtime/src/Service.php');
            $this->assertStringContainsString('withEvents(discover: false)', $runtimeService);

            $cacheCfgRaw = (string) file_get_contents($cellDir . '/config/cache.php');
            $this->assertMatchesRegularExpression("/'serializable_classes'\s*=>\s*false/", $cacheCfgRaw);
        }

        foreach (['central', 'crm', 'files', 'ai', 'verticals'] as $modDir) {
            $this->assertFileExists($this->repoRoot . '/modules/' . $modDir . '/.gitkeep');
        }
    }

    public function testPhysicalCellIsolation(): void
    {
        $crmCore = json_decode((string) file_get_contents($this->repoRoot . '/apps/crm/composer.json'), true);
        $crmReqs = array_keys($crmCore['require'] ?? []);
        $this->assertNotContains('laravel/reverb', $crmReqs);
        $this->assertNotContains('axiomasoft/tenant-postgres', $crmReqs);
        foreach ($crmReqs as $pkg) {
            $this->assertFalse(str_starts_with($pkg, 'axiomasoft/billium'), "crm must not require {$pkg}");
            $this->assertFalse(str_starts_with($pkg, 'axiomasoft/tariffler'), "crm must not require {$pkg}");
        }

        $controlPlane = json_decode((string) file_get_contents($this->repoRoot . '/apps/central/composer.json'), true);
        $cpReqs = array_keys($controlPlane['require'] ?? []);
        $this->assertNotContains('axiomasoft/commerz-subscriptions', $cpReqs);
        $this->assertNotContains('laravel/reverb', $cpReqs);

        foreach (['central', 'crm', 'files', 'feed', 'ai'] as $nonReverbCell) {
            $c = json_decode((string) file_get_contents($this->repoRoot . '/apps/' . $nonReverbCell . '/composer.json'), true);
            $this->assertArrayNotHasKey('laravel/reverb', $c['require'] ?? []);
        }
        $messenger = json_decode((string) file_get_contents($this->repoRoot . '/apps/messenger/composer.json'), true);
        $this->assertArrayHasKey('laravel/reverb', $messenger['require'] ?? []);
    }

    public function testSchemasAndManifestsValidateWithOpisAndForbidRemoteRefsAndVerticalInTx(): void
    {
        $validator = new Validator();
        $validator->setMaxErrors(5);
        // Zero remote http:// or https:// $ref resolvers are registered on $validator->resolver() (W7 SSRF protection).

        // 1. Assert zero external http:// / https:// $ref in all schema files
        $schemaFiles = array_merge(
            glob($this->repoRoot . '/architecture/schemas/*.schema.json') ?: [],
            glob($this->repoRoot . '/contracts/_shared/*.schema.json') ?: []
        );
        $this->assertGreaterThanOrEqual(18, count($schemaFiles));
        foreach ($schemaFiles as $schemaFile) {
            $decoded = json_decode((string) file_get_contents($schemaFile), false, 512, JSON_THROW_ON_ERROR);
            $this->assertNoExternalRefs($decoded, $schemaFile);
        }

        // 2. Validate all architecture/manifests/*.json against architecture/schemas/*.schema.json
        $manifestFiles = glob($this->repoRoot . '/architecture/manifests/*.json') ?: [];
        $this->assertGreaterThanOrEqual(9, count($manifestFiles));
        foreach ($manifestFiles as $manifestFile) {
            $data = json_decode((string) file_get_contents($manifestFile), false, 512, JSON_THROW_ON_ERROR);
            $this->assertObjectHasProperty('$schema', $data, "Missing \$schema in {$manifestFile}");
            $rawSchemaRef = (string) $data->{'$schema'};
            $schemaPath = str_starts_with($rawSchemaRef, '../../../architecture/schemas/')
                ? realpath($this->repoRoot . '/architecture/schemas/' . basename($rawSchemaRef))
                : realpath(dirname($manifestFile) . '/' . $rawSchemaRef);
            $this->assertNotFalse($schemaPath, "Cannot resolve \$schema for {$manifestFile}: {$rawSchemaRef}");
            $schema = json_decode((string) file_get_contents($schemaPath), false, 512, JSON_THROW_ON_ERROR);
            $result = $validator->validate($data, $schema);
            $this->assertTrue(
                $result->isValid(),
                "Schema validation failed for {$manifestFile}: " . ($result->error() !== null ? json_encode((new ErrorFormatter())->format($result->error())) : '')
            );
        }

        // 3. Validate all 5 apps/*/service.json against architecture/schemas/service.schema.json
        $serviceSchema = json_decode((string) file_get_contents($this->repoRoot . '/architecture/schemas/service.schema.json'), false, 512, JSON_THROW_ON_ERROR);
        foreach (['central', 'crm', 'files', 'messenger', 'feed', 'ai'] as $cell) {
            $svcPath = $this->repoRoot . "/apps/{$cell}/service.json";
            $svcData = json_decode((string) file_get_contents($svcPath), false, 512, JSON_THROW_ON_ERROR);
            $res = $validator->validate($svcData, $serviceSchema);
            $this->assertTrue(
                $res->isValid(),
                "service.json validation failed for {$cell}: " . ($res->error() !== null ? json_encode((new ErrorFormatter())->format($res->error())) : '')
            );
        }

        // 4. Validate all contracts/_shared/*.schema.json examples against their own schemas
        $sharedContracts = array_values(array_filter(
            glob($this->repoRoot . '/contracts/_shared/*.schema.json') ?: [],
            static fn (string $path): bool => !in_array(basename($path), [
                'mcp-tool-descriptor.legacy.schema.json',
                'problem-details.v2.schema.json',
            ], true),
        ));
        $this->assertCount(9, $sharedContracts);
        foreach ($sharedContracts as $contractPath) {
            $schema = json_decode((string) file_get_contents($contractPath), false, 512, JSON_THROW_ON_ERROR);
            $this->assertNotEmpty($schema->examples ?? [], "Expected examples in {$contractPath}");
            foreach ($schema->examples as $idx => $example) {
                $res = $validator->validate($example, $schema);
                $this->assertTrue(
                    $res->isValid(),
                    "Example #{$idx} in {$contractPath} failed validation: " . ($res->error() !== null ? json_encode((new ErrorFormatter())->format($res->error())) : '')
                );
            }
        }

        // 5. Negative W7/W12 test: adding modules/verticals/* entry to in-tx-allowlist.json MUST fail schema validation
        $inTxSchema = json_decode((string) file_get_contents($this->repoRoot . '/architecture/schemas/in-tx-allowlist.schema.json'), false, 512, JSON_THROW_ON_ERROR);
        $inTxData = json_decode((string) file_get_contents($this->repoRoot . '/architecture/manifests/in-tx-allowlist.json'), false, 512, JSON_THROW_ON_ERROR);
        $inTxData->entries[] = (object) [
            'id' => 'construction_illegal',
            'caller' => 'Construction',
            'callee' => 'Crm',
            'port' => 'FlexCrm\\Verticals\\Construction\\Contracts\\IllegalPort',
            'path' => 'modules/verticals/Construction/Contracts/IllegalPort.php',
            'attribute' => 'InTransactionPort',
            'rationale' => 'Should be rejected by schema',
            'extraction_plan' => 'co-locate',
        ];
        $negRes = $validator->validate($inTxData, $inTxSchema);
        $this->assertFalse($negRes->isValid(), 'Adding modules/verticals/* entry to in-tx-allowlist.json MUST fail schema validation.');

        // 6. Negative test: advisory lock seed 0 MUST fail schema validation
        $seedSchema = json_decode((string) file_get_contents($this->repoRoot . '/architecture/schemas/advisory-lock-seeds.schema.json'), false, 512, JSON_THROW_ON_ERROR);
        $seedData = json_decode((string) file_get_contents($this->repoRoot . '/architecture/manifests/advisory-lock-seeds.json'), false, 512, JSON_THROW_ON_ERROR);
        $seedData->seeds[] = (object) [
            'seed' => 0,
            'name' => 'illegal_zero_seed',
            'lock_fn' => 'pg_try_advisory_xact_lock',
            'owner' => 'packages/wire',
            'scope' => 'tenant_db',
            'contention_http_status' => 409,
            'rationale' => 'Should be rejected by schema',
        ];
        $this->assertFalse($validator->validate($seedData, $seedSchema)->isValid(), 'Seed 0 MUST be rejected.');

        // 7. Resource budget exact 32.0 GiB / 21 containers arithmetic check
        $budgets = json_decode((string) file_get_contents($this->repoRoot . '/architecture/manifests/resource-budgets.json'), true, 512, JSON_THROW_ON_ERROR);
        $sumMib = array_sum(array_column($budgets['containers'], 'mem_limit_mib'));
        $this->assertCount(21, $budgets['containers']);
        $this->assertSame(32768, $sumMib);
        $this->assertEquals(32, $sumMib / 1024);

        // 8. Capabilities operations & events counts > 0
        $caps = json_decode((string) file_get_contents($this->repoRoot . '/architecture/manifests/capabilities.json'), true, 512, JSON_THROW_ON_ERROR);
        $opsCount = array_sum(array_map(static fn (array $w): int => count($w['operations']), $caps['wire_capabilities']));
        $this->assertGreaterThan(0, $opsCount);
        $this->assertGreaterThan(0, count($caps['event_capabilities']));
    }

    private function assertNoExternalRefs(mixed $node, string $file): void
    {
        if (is_object($node)) {
            foreach (get_object_vars($node) as $k => $v) {
                if ($k === '$ref' && is_string($v)) {
                    $this->assertFalse(
                        str_starts_with($v, 'http://') || str_starts_with($v, 'https://'),
                        "External network \$ref '{$v}' forbidden in {$file}"
                    );
                }
                $this->assertNoExternalRefs($v, $file);
            }
        } elseif (is_array($node)) {
            foreach ($node as $item) {
                $this->assertNoExternalRefs($item, $file);
            }
        }
    }

    /**
     * @return array{dir:string,commit:string}
     */
    private function createFixtureGitRepo(string $name, string $pkgName): array
    {
        $dir = $this->tmpDir . '/src-' . $name;
        mkdir($dir . '/packages/core', 0775, true);
        file_put_contents($dir . '/packages/core/composer.json', json_encode([
            'name' => $pkgName,
            'version' => '1.0.0',
        ], JSON_PRETTY_PRINT));

        $this->runCmd(['git', '-C', $dir, 'init', '-q']);
        $this->runCmd(['git', '-C', $dir, 'add', '.']);
        $this->runCmd(['git', '-C', $dir, '-c', 'user.name=Test', '-c', 'user.email=test@example.invalid', 'commit', '-q', '-m', 'init']);
        $rev = $this->runCmd(['git', '-C', $dir, 'rev-parse', 'HEAD']);

        return ['dir' => $dir, 'commit' => trim($rev['stdout'])];
    }

    private function writeFixtureManifest(array $repos): string
    {
        $path = $this->tmpDir . '/manifest-' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($path, json_encode([
            'schema_version' => 1,
            'profile' => 'm1-mvp',
            'repositories' => $repos,
        ], JSON_PRETTY_PRINT));

        return $path;
    }

    /**
     * @return array{code:int,stdout:string,stderr:string}
     */
    private function runFetchPrivate(array $args): array
    {
        return $this->runCmd(array_merge([PHP_BINARY, $this->fetchPrivateBin], $args));
    }

    /**
     * @return array{code:int,stdout:string,stderr:string}
     */
    private function runCmd(array $command): array
    {
        $proc = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($proc);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]) ?: '';
        $stderr = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);

        return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    private function rmRf(string $dir): void
    {
        if (is_link($dir) || is_file($dir)) {
            @unlink($dir);
            return;
        }
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $item) {
            $p = $item->getPathname();
            if ($item->isLink() || !$item->isDir()) {
                @unlink($p);
            } else {
                @rmdir($p);
            }
        }
        @rmdir($dir);
    }
}
