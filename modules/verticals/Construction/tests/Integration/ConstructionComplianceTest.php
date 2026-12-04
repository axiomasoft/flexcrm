<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Tests\Integration;

use Closure;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Testing\Verticals\VerticalComplianceSuite;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use FlexCrm\Sdk\Verticals\VerticalModule;
use FlexCrm\Verticals\Construction\Application\Queries\ListSitesInput;
use FlexCrm\Verticals\Construction\Application\Queries\ListSitesQuery;
use FlexCrm\Verticals\Construction\ConstructionModule;
use FlexCrm\Verticals\Construction\Domain\Contracts\SiteContractorRepository;
use FlexCrm\Verticals\Construction\Domain\Contracts\SiteRepository;
use FlexCrm\Verticals\Construction\Domain\Entities\ConstructionSite;
use FlexCrm\Verticals\Construction\Domain\Entities\SiteContractorAssignment;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use ReflectionMethod;

$repoRoot = dirname(__DIR__, 5);
require_once $repoRoot.'/packages/testing/tests/bootstrap.php';
foreach ([
    '/packages/kernel/src/Identifiers/UuidV7.php',
    '/packages/kernel/src/Json/JsonObject.php',
    '/packages/kernel/src/Json/DuplicateJsonKeyException.php',
    '/packages/kernel/src/Json/StreamingJsonLexer.php',
    '/packages/kernel/src/Json/JcsCanonicalizer.php',
    '/packages/kernel/src/Json/JcsDigest.php',
    '/packages/kernel/src/Problem/ProblemCategory.php',
    '/packages/kernel/src/Problem/FieldViolation.php',
    '/packages/kernel/src/Problem/DomainProblem.php',
    '/packages/kernel/src/Database/RlsPolicyBuilder.php',
    '/packages/kernel/src/Database/FlexTenantMigration.php',
    '/packages/runtime/src/Operations/BoundarySchemaPolicy.php',
    '/packages/runtime/src/Operations/RecursiveBoundarySchemaValidator.php',
    '/packages/runtime/src/Operations/ManifestCompiler.php',
    '/packages/sdk/src/ValueObjects/UuidV7.php',
    '/packages/sdk/src/Attributes/RequiresEntitlement.php',
    '/packages/sdk/src/Attributes/RequiresPermission.php',
    '/packages/sdk/src/Attributes/HttpMethod.php',
    '/packages/sdk/src/Attributes/IdempotencyPolicy.php',
    '/packages/sdk/src/Attributes/HitlPolicy.php',
    '/packages/sdk/src/Attributes/Operation.php',
    '/packages/sdk/src/Attributes/ExposeRest.php',
    '/packages/sdk/src/Attributes/ExposeWire.php',
    '/packages/sdk/src/Attributes/ExposeMcp.php',
    '/packages/sdk/src/Attributes/FromQuery.php',
    '/packages/sdk/src/Access/FieldAccessMode.php',
    '/packages/sdk/src/Access/PermissionDefinition.php',
    '/packages/sdk/src/Access/RolePresetGrant.php',
    '/packages/sdk/src/Access/PermissionCatalogContributor.php',
    '/packages/sdk/src/Entity/EntityTypeKey.php',
    '/packages/sdk/src/Entity/EntityRef.php',
    '/packages/sdk/src/Entity/DiscussionProfile.php',
    '/packages/sdk/src/Entity/DriveProfile.php',
    '/packages/sdk/src/Entity/RetentionProfile.php',
    '/packages/sdk/src/Entity/EntityTypeDescriptor.php',
    '/packages/sdk/src/Entity/EntityTypeContributor.php',
    '/packages/sdk/src/Settings/SettingsScopeLevel.php',
    '/packages/sdk/src/Settings/SettingDefinition.php',
    '/packages/sdk/src/Settings/ModuleSettingsContributor.php',
    '/packages/sdk/src/Operations/OperationContext.php',
    '/packages/sdk/src/Verticals/PurgeBlocker.php',
    '/packages/sdk/src/Verticals/VerticalEntityTypeContributor.php',
    '/packages/sdk/src/Verticals/VerticalLifecycleHook.php',
    '/packages/sdk/src/Verticals/VerticalModule.php',
    '/packages/testing/src/Verticals/VerticalComplianceSuite.php',
    '/modules/verticals/Construction/src/Domain/Contracts/SiteRepository.php',
    '/modules/verticals/Construction/src/Domain/Contracts/SiteContractorRepository.php',
    '/modules/verticals/Construction/src/Domain/Contracts/Ks2ActRepository.php',
    '/modules/verticals/Construction/src/Infrastructure/Sdk/ConstructionPermissionCatalog.php',
    '/modules/verticals/Construction/src/Infrastructure/Sdk/ConstructionEntityTypeContributor.php',
    '/modules/verticals/Construction/src/Infrastructure/Sdk/ConstructionSettingsContributor.php',
    '/modules/verticals/Construction/src/Infrastructure/Sdk/ConstructionLifecycleHook.php',
    '/modules/verticals/Construction/src/ConstructionModule.php',
    '/modules/verticals/Construction/src/Application/Queries/ListSitesQuery.php',
] as $relFile) {
    if (is_file($repoRoot.$relFile)) {
        require_once $repoRoot.$relFile;
    }
}

final class ConstructionComplianceTest extends VerticalComplianceSuite
{
    private string $tempSrcDir = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempSrcDir = sys_get_temp_dir().'/flexcrm-e92-compliance-'.bin2hex(random_bytes(6));
        self::assertTrue(mkdir($this->tempSrcDir, 0700, true));

        $srcRoot = dirname(__DIR__, 2).'/src';
        $copyTargets = [
            'ConstructionModule.php',
            'Domain/Entities',
            'Domain/ValueObjects',
            'Domain/Policies',
            'Domain/Contracts',
            'Application',
            'Infrastructure/Persistence',
            'Infrastructure/Validators',
            'Infrastructure/Edo',
            'Infrastructure/Sdk',
            'Presentation/KsTypstContextBuilder.php',
        ];

        foreach ($copyTargets as $rel) {
            $src = $srcRoot.'/'.$rel;
            $dst = $this->tempSrcDir.'/'.$rel;
            if (is_file($src)) {
                @mkdir(dirname($dst), 0700, true);
                copy($src, $dst);
            } elseif (is_dir($src)) {
                $this->copyDir($src, $dst);
            }
        }
    }

    protected function tearDown(): void
    {
        if ($this->tempSrcDir !== '' && is_dir($this->tempSrcDir)) {
            $this->removeDir($this->tempSrcDir);
        }
        parent::tearDown();
    }

    protected function verticalSlug(): string
    {
        return 'construction';
    }

    protected function verticalManifestPath(): string
    {
        return dirname(__DIR__, 2).'/manifest/app-manifest.v2.json';
    }

    protected function verticalSourceDirectory(): string
    {
        return $this->tempSrcDir;
    }

    protected function verticalMigrationDirectory(): ?string
    {
        return dirname(__DIR__, 2).'/migrations/vert-construction';
    }

    protected function gucPrefix(): string
    {
        return 'flexcrm';
    }

    protected function scopeGucNoun(): string
    {
        return 'company';
    }

    protected function runtimeRoleName(): string
    {
        return 'crm_core_runtime';
    }

    protected function rlsConnection(): ?ConnectionInterface
    {
        return new ConstructionRecordingConnection();
    }

    protected function attemptAppEntryAsOwnerWithoutPersonalSeat(): int
    {
        $query = new ListSitesQuery(
            sites: new class implements SiteRepository
            {
                public function findById(string $accountId, string $companyId, string $siteId, bool $forUpdate = false): ?ConstructionSite
                {
                    return null;
                }

                public function listForCompany(string $accountId, string $companyId, ?string $status = null): array
                {
                    return [];
                }

                public function listByIds(string $accountId, array $siteIds, ?string $status = null): array
                {
                    return [];
                }

                public function save(ConstructionSite $site): void {}
            },
            contractors: new class implements SiteContractorRepository
            {
                public function findActiveAssignment(string $accountId, string $siteId, string $externalUserId): ?SiteContractorAssignment
                {
                    return null;
                }

                public function listActiveForUser(string $accountId, string $externalUserId): array
                {
                    return [];
                }

                public function listBySite(string $accountId, string $companyId, string $siteId): array
                {
                    return [];
                }

                public function save(SiteContractorAssignment $assignment): void {}
            },
        );

        $ownerWithoutSeatCtx = new OperationContext(
            accountId: SdkUuidV7::fromString(UuidV7::generate()),
            activeCompanyId: SdkUuidV7::fromString(UuidV7::generate()),
            companyMode: 'company',
            visibleCompanyIds: [UuidV7::generate()],
            actorUserId: SdkUuidV7::fromString(UuidV7::generate()),
            activeRoleId: SdkUuidV7::fromString(UuidV7::generate()),
            orgScopeLtree: 'root',
            licensedAppSlots: ['plan:base'],
            policyEpoch: 1,
            operationId: SdkUuidV7::fromString(UuidV7::generate()),
            idempotencyKey: null,
            traceparent: '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01',
            deadlineMonotonicNs: hrtime(true) + 5_000_000_000,
            channel: 'in_process',
        );

        // Fix visibleCompanyIds to contain activeCompanyId
        $companyId = $ownerWithoutSeatCtx->activeCompanyId?->value ?? UuidV7::generate();
        $ownerCtx = new OperationContext(
            accountId: $ownerWithoutSeatCtx->accountId,
            activeCompanyId: SdkUuidV7::fromString($companyId),
            companyMode: 'company',
            visibleCompanyIds: [$companyId],
            actorUserId: $ownerWithoutSeatCtx->actorUserId,
            activeRoleId: $ownerWithoutSeatCtx->activeRoleId,
            orgScopeLtree: 'root',
            licensedAppSlots: ['plan:base'],
            policyEpoch: 1,
            operationId: $ownerWithoutSeatCtx->operationId,
            idempotencyKey: null,
            traceparent: $ownerWithoutSeatCtx->traceparent,
            deadlineMonotonicNs: $ownerWithoutSeatCtx->deadlineMonotonicNs,
            channel: 'in_process',
        );

        $_out = $query->execute(new ListSitesInput(), $ownerCtx);

        return 200;
    }

    #[Test]
    public function rejectsOwnerWithoutAppConstructionSeat(): void
    {
        // 1. Entry point denial (`403 entitlements.app_seat_required`)
        $this->testCompliance05OwnerWithoutAppSeatDenied();

        // 2. RLS migration enforces `r_<tbl>_vert_sel` checking `flexcrm.read_verticals` across all 9 tables
        $rlsMigration = require dirname(__DIR__, 2).'/migrations/vert-construction/2026_01_01_000200_apply_vert_construction_rls.php';
        $conn = new ConstructionRecordingConnection();
        $upTenant = new ReflectionMethod($rlsMigration, 'upTenant');
        $upTenant->invoke($rlsMigration, $conn, new RlsPolicyBuilder($conn, 'vert_construction'));

        $allSql = implode("\n", $conn->statements);
        self::assertStringContainsString("current_setting('flexcrm.read_verticals'", $allSql);
        self::assertStringContainsString("current_setting('flexcrm.write_verticals'", $allSql);
        self::assertStringContainsString('trg_guard_finalized_ks2_immutability', $allSql);
        self::assertStringContainsString('GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA vert_construction TO crm_core_runtime', $allSql);
        self::assertStringNotContainsString('GRANT CREATE ON SCHEMA vert_construction TO crm_core_runtime', $allSql);
    }

    #[Test]
    public function verifiesPureCompositionAndSdkContributors(): void
    {
        $module = new ConstructionModule();
        self::assertInstanceOf(VerticalModule::class, $module);
        self::assertSame('construction', $module->slug());
        self::assertFileExists($module->manifestPath());

        $ref = new ReflectionClass($module);
        self::assertFalse($ref->getParentClass(), 'ConstructionModule must use pure composition with zero extends.');

        self::assertCount(5, $module->entityTypes()->entityTypes());
        self::assertCount(16, $module->permissions()->permissions());
        self::assertCount(5, $module->permissions()->rolePresetGrants());
        self::assertCount(4, $module->settings()->settings());

        $seeds = $module->lifecycle()->seedDefaults(UuidV7::generate(), '2.1.0');
        self::assertCount(8, $seeds);
    }

    private function copyDir(string $src, string $dst): void
    {
        @mkdir($dst, 0700, true);
        foreach (scandir($src) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $s = $src.'/'.$item;
            $d = $dst.'/'.$item;
            if (is_dir($s)) {
                $this->copyDir($s, $d);
            } else {
                copy($s, $d);
            }
        }
    }

    private function removeDir(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir.'/'.$item;
            if (is_dir($path)) {
                $this->removeDir($path);
            } else {
                unlink($path);
            }
        }
        rmdir($dir);
    }
}

final class ConstructionRecordingConnection implements ConnectionInterface
{
    /** @var list<string> */
    public array $statements = [];

    public function table($table, $as = null) { throw new \BadMethodCallException(); }
    public function raw($value) { return $value; }
    public function selectOne($query, $bindings = [], $useReadPdo = true): mixed { return null; }
    public function scalar($query, $bindings = [], $useReadPdo = true): mixed { return null; }
    public function select($query, $bindings = [], $useReadPdo = true): array { return []; }
    public function cursor($query, $bindings = [], $useReadPdo = true): \Generator { yield from []; }
    public function insert($query, $bindings = []): bool { $this->statements[] = (string) $query; return true; }
    public function update($query, $bindings = []): int { $this->statements[] = (string) $query; return 0; }
    public function delete($query, $bindings = []): int { $this->statements[] = (string) $query; return 0; }
    public function statement($query, $bindings = []): bool { $this->statements[] = (string) $query; return true; }
    public function affectingStatement($query, $bindings = []): int { $this->statements[] = (string) $query; return 0; }
    public function unprepared($query): bool { $this->statements[] = (string) $query; return true; }
    public function prepareBindings(array $bindings): array { return $bindings; }
    public function transaction(Closure $callback, $attempts = 1): mixed { return $callback($this); }
    public function beginTransaction(): void {}
    public function commit(): void {}
    public function rollBack($toLevel = null): void {}
    public function transactionLevel(): int { return 0; }
    public function pretend(Closure $callback): array { return []; }
    public function getDatabaseName(): string { return 'flexcrm_test_e92'; }
}
