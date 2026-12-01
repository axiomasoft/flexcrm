<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Tests;

use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Modules\DocumentVault\Tests\FilesTestScope;
use FlexCrm\Modules\DocumentVault\Tests\VaultAclDatabaseTestCase;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\PermissionScope;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\PermissionVersionsRepository;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use Vaulter\Collaboration\Revocation\PermissionVersions;

final class CollaborationGrantRevocationTest extends VaultAclDatabaseTestCase
{
    public function testLargeGrantRevocationBumpsOnlyInheritingRooms(): void
    {
        $company = (string) Str::uuid7();
        $reads = $this->app->make(PermissionVersions::class);
        $this->app->make(OfficeFilesTransactionContext::class)->run(
            $this->runtimeConnection(), FilesTestScope::forCompany($company),
            function (Connection $db) use ($company, $reads): void {
                ['drive' => $drive, 'root' => $root] = self::seedDrive($db, $company);
                $granted = (string) Str::uuid7();
                self::seedNode($db, $company, $drive, $granted, $root);
                $boundary = (string) Str::uuid7();
                self::seedNode($db, $company, $drive, $boundary, $granted);
                $db->table('files.v_nodes')->where('tenant_id', $company)->where('id', $boundary)->update(['inherit_grants' => false]);
                $sibling = (string) Str::uuid7();
                $blocked = (string) Str::uuid7();
                self::seedNode($db, $company, $drive, $sibling, $root, 'document');
                self::seedNode($db, $company, $drive, $blocked, $boundary, 'document');

                $affected = [];
                for ($i = 0; $i < 51; $i++) {
                    $affected[] = $node = (string) Str::uuid7();
                    self::seedNode($db, $company, $drive, $node, $granted, 'document');
                }
                $grant = self::insertGrant($db, $company, $granted, 'subtree');
                self::assertSame(1, $db->table('files.v_node_grants')->where('tenant_id', $company)->where('id', $grant)->delete());

                foreach ($affected as $node) {
                    self::assertSame(2, $reads->current($drive, $node)->node);
                }
                foreach ([$sibling, $blocked] as $node) {
                    self::assertSame(['drive' => 0, 'node' => 0, 'subject' => 0, 'global' => 0], $reads->current($drive, $node)->toClaim());
                }
            },
        );
    }

    public function testGrantDeletionWaitsForHubFenceAndCommits(): void
    {
        $db = $this->runtimeConnection();
        $company = (string) Str::uuid7();
        $scope = FilesTestScope::forCompany($company);
        $transaction = $this->app->make(OfficeFilesTransactionContext::class);
        [$node, $grant] = $transaction->run($db, $scope, static function (Connection $db) use ($company): array {
            ['drive' => $drive, 'root' => $root] = self::seedDrive($db, $company);
            $node = (string) Str::uuid7();
            self::seedNode($db, $company, $drive, $node, $root, 'document');

            return [$node, self::insertGrant($db, $company, $node, 'item')];
        });

        $session = 'collab-revocation-'.$grant;
        $process = proc_open(['psql', '-XAt', '-v', 'ON_ERROR_STOP=1'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, [
            'PATH' => (string) getenv('PATH'),
            'PGHOST' => (string) $db->getConfig('host'),
            'PGPORT' => (string) $db->getConfig('port'),
            'PGDATABASE' => $db->getDatabaseName(),
            'PGUSER' => (string) $db->getConfig('username'),
            'PGPASSWORD' => (string) $db->getConfig('password'),
            'PGAPPNAME' => $session,
        ]);
        self::assertIsResource($process);
        try {
            $transaction->run($db, $scope, function (Connection $db) use ($company, $node, $grant, $session, $pipes): void {
                $this->app->make(PermissionVersionsRepository::class)->lockForWrite($db, $company, [PermissionScope::forVector('node', $node)]);
                fwrite($pipes[0], <<<SQL
                    BEGIN;
                    SET LOCAL statement_timeout = '6s';
                    SET LOCAL flexcrm.company_id = '$company';
                    SET LOCAL vaulter.tenant_id = '$company';
                    DELETE FROM files.v_node_grants WHERE tenant_id = '$company' AND id = '$grant';
                    COMMIT;
                    SQL);
                fclose($pipes[0]);
                $deadline = hrtime(true) + 2_000_000_000;
                do {
                    $db->selectOne('SELECT pg_catalog.pg_stat_clear_snapshot()');
                    $activity = $db->selectOne('SELECT wait_event FROM pg_catalog.pg_stat_activity WHERE application_name = ?', [$session]);
                    if ($activity?->wait_event === 'advisory') {
                        return;
                    }
                    usleep(10_000);
                } while (hrtime(true) < $deadline);
                self::fail('Grant deletion did not wait for the in-flight hub transaction.');
            });
            self::assertStringContainsString('DELETE 1', stream_get_contents($pipes[1]));
            self::assertSame('', stream_get_contents($pipes[2]));
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            proc_close($process);
        }

        $transaction->run($db, $scope, function (Connection $db) use ($company, $node, $grant): void {
            self::assertFalse($db->table('files.v_node_grants')->where('tenant_id', $company)->where('id', $grant)->exists());
            self::assertSame(2, $this->app->make(PermissionVersions::class)->of('node:'.$node));
        });
    }

    private static function insertGrant(Connection $db, string $company, string $node, string $scope): string
    {
        $grant = (string) Str::uuid7();
        $db->table('files.v_node_grants')->insert([
            'id' => $grant, 'tenant_id' => $company, 'node_id' => $node, 'subject_type' => 'org_company',
            'subject_id' => $company, 'role_key' => 'reader', 'role_version' => 1, 'scope' => $scope,
        ]);

        return $grant;
    }
}
