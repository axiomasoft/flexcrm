<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Tests;

use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories\PgNodeBatchReader;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;

final class NodeBatchReadTest extends TestCase
{
    private const string SECOND = '0194f3a0-0005-7000-8000-000000000016';
    private const string SECOND_DRIVE = '0194f3a0-0005-7000-8000-000000000026';
    private const string TRASHED = '0194f3a0-0005-7000-8000-000000000017';
    private const string TRASHED_DRIVE = '0194f3a0-0005-7000-8000-000000000027';
    private const string OTHER = '0194f3a0-0005-7000-8000-000000000018';
    private const string OTHER_DRIVE = '0194f3a0-0005-7000-8000-000000000019';
    private const string MISSING = '0194f3a0-0005-7000-8000-00000000001a';

    public function testAclBatchLoadsVisibleNodesInOneQuery(): void
    {
        VaultDatabaseFixture::run($this, function (Application $app, Connection $db): void {
            $company = ['tenant_id' => FilesTestScope::COMPANY];
            $db->table('v_drives')->insert([
                $company + [
                    'id' => self::SECOND_DRIVE, 'profile' => 'default', 'owner_id' => self::SECOND,
                    'owner_type' => 'user', 'name' => 'Second', 'disk' => 'vaulter_s3',
                ],
                $company + [
                    'id' => self::TRASHED_DRIVE, 'profile' => 'default', 'owner_id' => self::TRASHED,
                    'owner_type' => 'user', 'name' => 'Trashed', 'disk' => 'vaulter_s3',
                ],
                [
                    'tenant_id' => FilesTestScope::OTHER_COMPANY, 'id' => self::OTHER_DRIVE, 'profile' => 'default',
                    'owner_id' => self::OTHER, 'owner_type' => 'user', 'name' => 'Other', 'disk' => 'vaulter_s3',
                ],
            ]);
            $db->table('v_nodes')->insert($company + [
                'id' => self::SECOND, 'drive_id' => self::SECOND_DRIVE, 'profile' => 'default',
                'kind' => 'file', 'name' => 'second.txt', 'name_key' => 'second.txt',
            ]);
            $db->table('v_nodes')->insert($company + [
                'id' => self::TRASHED, 'drive_id' => self::TRASHED_DRIVE, 'profile' => 'default',
                'kind' => 'file', 'name' => 'trashed.txt', 'name_key' => 'trashed.txt',
                'trashed_at' => '2026-05-01 00:00:00',
            ]);
            $db->table('v_nodes')->insert([
                'tenant_id' => FilesTestScope::OTHER_COMPANY, 'id' => self::OTHER, 'drive_id' => self::OTHER_DRIVE,
                'profile' => 'default', 'kind' => 'file', 'name' => 'other.txt', 'name_key' => 'other.txt',
            ]);

            $db->enableQueryLog();
            $db->flushQueryLog();
            $visible = $app->make(PgNodeBatchReader::class)->findVisible(FilesTestScope::forCompany(), [
                self::TRASHED,
                self::SECOND,
                'not-a-uuid',
                self::OTHER,
                self::MISSING,
                VaultDatabaseFixture::NODE,
            ]);

            $nodeReads = 0;
            foreach ($db->getQueryLog() as $entry) {
                if (str_contains(strtolower((string) $entry['query']), 'v_nodes')) {
                    $nodeReads++;
                }
            }

            self::assertSame(1, $nodeReads);
            self::assertSame([self::SECOND, VaultDatabaseFixture::NODE], array_keys($visible));
            self::assertSame(FilesTestScope::COMPANY, $visible[self::SECOND]->tenant_id);
            self::assertNull($visible[self::SECOND]->trashed_at);
        });
    }
}
