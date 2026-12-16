<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Tests;

use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Queries\AccessibleNodes;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Queries\DeletionHolds;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Queries\HeldTargets;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Queries\HoldCoverage;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Queries\StorageUsage;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories\ComplianceTransaction;
use Illuminate\Database\Connection;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Str;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\Drive\Repositories\TenantDriveQueries;

require_once __DIR__.'/SeedsVaultDrive.php';

#[Group('live-postgres')]
final class TenantDriveQueriesTest extends TestCase
{
    use SeedsVaultDrive;

    public function testGrantsAreFilteredBeforeTheCursorAndDoNotCrossAnInheritanceBoundary(): void
    {
        $this->withDrive(static function (Connection $db, string $company, string $drive, string $root): void {
            $child = (string) Str::uuid7();
            $private = (string) Str::uuid7();
            self::seedNode($db, $company, $drive, $child, $root);
            self::seedNode($db, $company, $drive, $private, $root);
            $db->table('files.v_nodes')->where('id', $private)->update(['inherit_grants' => false]);
            $db->table('files.v_node_grants')->insert([
                'id' => (string) Str::uuid7(), 'tenant_id' => $company, 'node_id' => $root,
                'subject_type' => 'org_company', 'subject_id' => $company,
                'role_key' => 'reader', 'role_version' => 1, 'scope' => 'subtree',
            ]);

            $query = new AccessibleNodes(new RoleRegistry(), new DatabaseOptions());
            $subjects = [new Subject('org_company', $company)];
            self::assertSame([$root], $query->listIds($db, $company, $drive, $subjects, false, null, 1));
            self::assertSame([$child], $query->listIds($db, $company, $drive, $subjects, false, $root, 10));
            self::assertSame([], $query->listIds($db, $company, $drive, [], false, null, 10));
            self::assertSame([$root, $child, $private], $query->listIds($db, $company, $drive, [], true, null, 10));

            $db->table('files.v_node_grants')->where('node_id', $root)->update(['expires_at' => '2000-01-01']);
            self::assertSame([], $query->listIds($db, $company, $drive, $subjects, false, null, 10));
            ComplianceTransaction::bind($db, FilesTestScope::COMPANY, FilesTestScope::OTHER_COMPANY);
            self::assertSame([], $query->listIds($db, $company, $drive, [], true, null, 10));
        });
    }

    public function testHeldRevisionsBlockAncestorDeletionAndSharedBytesAreCountedOnce(): void
    {
        $this->withDrive(static function (Connection $db, string $company, string $drive, string $root): void {
            $file = (string) Str::uuid7();
            $node = (string) Str::uuid7();
            $sibling = (string) Str::uuid7();
            self::seedNode($db, $company, $drive, $node, $root, 'file');
            self::seedNode($db, $company, $drive, $sibling, $root);
            $db->table('files.v_files')->insert(['id' => $file, 'tenant_id' => $company, 'node_id' => $node]);
            $data = (string) Str::uuid7();
            $chunk = (string) Str::uuid7();
            $manifest = (string) Str::uuid7();
            $other = (string) Str::uuid7();
            foreach ([$data => 200, $chunk => 30, $manifest => 7, $other => 11] as $id => $size) {
                $db->table('files.v_blobs')->insert([
                    'id' => $id, 'tenant_id' => $company, 'sha256' => hash('sha256', $id), 'size_bytes' => $size,
                    'scope_key' => $company, 'storage_key' => $id, 'status' => 'committed',
                ]);
            }
            $tables = new DatabaseOptions();
            $usage = new StorageUsage($tables);
            $deletion = new DeletionHolds($db, $tables);
            self::assertFalse($deletion->blocks($company, $drive, []));
            self::assertSame('248', $usage->sampleInTransaction($db, $company)->series()['storage.active_bytes']);
            foreach ([1, 2] as $number) {
                $revision = (string) Str::uuid7();
                $db->table('files.v_file_revisions')->insert([
                    'id' => $revision, 'tenant_id' => $company, 'file_id' => $file, 'number' => $number,
                    'blob_id' => $data, 'manifest_blob_id' => $manifest, 'sha256' => hash('sha256', $data),
                    'size_bytes' => 200, 'original_name' => 'held.txt', 'status' => 'committed',
                ]);
                $db->table('files.v_file_revision_blobs')->insert([
                    'tenant_id' => $company, 'file_revision_id' => $revision, 'blob_id' => $chunk,
                ]);
                self::hold($db, $company, $drive, 'file_revision', $revision);
            }

            self::assertTrue($deletion->blocks($company, $drive, []));
            self::assertTrue($deletion->blocks($company, $drive, [$root]));
            self::assertTrue($deletion->blocks($company, $drive, [$node]));
            self::assertFalse($deletion->blocks($company, $drive, [$sibling]));
            self::assertSame(['storage.active_bytes' => '11', 'storage.legal_hold_bytes' => '237'],
                $usage->sampleInTransaction($db, $company)->series());

            $targets = (new HeldTargets($db, $tables))->evaluate(FilesTestScope::COMPANY, $company, [
                ['target_type' => 'node', 'target_id' => $node],
                ['target_type' => 'node', 'target_id' => $sibling],
            ]);
            self::assertCount(2, $targets['node:'.$node]['hold_ids']);
            self::assertFalse($targets['node:'.$sibling]['held']);

            $coverage = new HoldCoverage($db, new TenantDriveQueries($db, $company, $tables, 'files'));
            $protected = $db->table('files.v_nodes as n')->where('n.tenant_id', $company)
                ->select(['n.id as node_id', 'n.id as lookup_id', 'n.tenant_id as company_id']);
            self::assertSame([$node], $db->query()->fromSub($protected, 't')
                ->whereExists($coverage->documents(purging: true))->pluck('node_id')->all());

            self::hold($db, $company, $drive, 'node', $root);
            self::assertTrue($deletion->blocks($company, $drive, [$sibling]));
            ComplianceTransaction::bind($db, FilesTestScope::COMPANY, FilesTestScope::OTHER_COMPANY);
            self::assertSame(['storage.active_bytes' => '0', 'storage.legal_hold_bytes' => '0'],
                $usage->sampleInTransaction($db, $company)->series());
        });
    }

    public function testOnlyOutstandingUploadsReserveSpace(): void
    {
        $this->withDrive(static function (Connection $db, string $company, string $drive): void {
            foreach ([['uploading', '2100-01-01', 12], ['assembled', '2100-01-01', 8],
                ['initiated', '2000-01-01', 30], ['aborted', '2100-01-01', 50]] as [$status, $expiry, $size]) {
                $db->table('files.v_upload_sessions')->insert([
                    'id' => (string) Str::uuid7(), 'tenant_id' => $company, 'drive_id' => $drive,
                    'upload_id' => (string) Str::uuid7(), 'status' => $status, 'expires_at' => $expiry, 'total_size_bytes' => $size,
                ]);
            }
            self::assertSame('20', (new StorageUsage(new DatabaseOptions()))->reservedBytes($db, $company));
        });
    }

    private static function hold(Connection $db, string $company, string $drive, string $type, string $id): void
    {
        $db->table('files.doc_legal_holds')->insert([
            'company_id' => $company, 'drive_id' => $drive, 'target_type' => $type, 'target_id' => $id,
            'basis_code' => 'audit', 'placed_by_user_id' => FilesTestScope::ACTOR,
        ]);
    }

    private function withDrive(callable $work): void
    {
        $dsn = getenv('FILES_RLS_TEST_DSN') ?: throw new RuntimeException('An isolated PG 19 test DSN is required.');
        $password = getenv('FILES_RLS_TEST_PASSWORD') ?: throw new RuntimeException('A test runtime credential is required.');
        $pdo = new PDO($dsn, 'office_files_runtime', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        self::assertSame('office_files_runtime', $pdo->query('SELECT current_user')->fetchColumn());
        self::assertFalse($pdo->query('SELECT rolsuper OR rolbypassrls FROM pg_roles WHERE rolname = current_user')->fetchColumn());
        self::assertGreaterThanOrEqual(190000, (int) $pdo->query('SHOW server_version_num')->fetchColumn());
        $name = $pdo->query('SELECT current_database()')->fetchColumn();
        self::assertMatchesRegularExpression('/(?:_test$|^acc_[0-9a-f]{16}_sim_[0-9a-f]+$)/', $name);
        $db = new PostgresConnection($pdo, $name, '', ['driver' => 'pgsql', 'name' => 'pgsql']);
        $db->beginTransaction();
        try {
            $company = (string) Str::uuid7();
            ComplianceTransaction::bind($db, FilesTestScope::COMPANY, $company, FilesTestScope::ACTOR);
            ['drive' => $drive, 'root' => $root] = self::seedDrive($db, $company);
            $work($db, $company, $drive, $root);
        } finally {
            $db->rollBack();
        }
    }
}
