<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Tests;

use DateTimeImmutable;
use FlexChassis\Kernel\Events\EventEnvelope;
use FlexCrm\Modules\DocumentVault\Domain\Acl\EntityAclProjectionRepository;
use FlexCrm\Modules\DocumentVault\Domain\Acl\EntityAclSnapshot;
use FlexCrm\Modules\DocumentVault\Domain\Acl\OrgProjectionRepository;
use FlexCrm\Modules\DocumentVault\Domain\LegalHold\LegalHoldPlacement;
use FlexCrm\Modules\DocumentVault\Domain\LegalHold\LegalHoldRepository;
use FlexCrm\Modules\DocumentVault\Domain\Upload\UploadRefusal;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories\PgStorageGaugeRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/VaultAclDatabaseTestCase.php';

#[Group('live-postgres')]
final class VaultProjectionAndStorageSqlTest extends VaultAclDatabaseTestCase
{
    public function testEntitySnapshotCreatesUuidGrantsAndReplacesOnlyOnANewerEpoch(): void
    {
        $company = (string) Str::uuid7();
        $entity = (string) Str::uuid7();
        $first = (string) Str::uuid7();
        $second = (string) Str::uuid7();
        $scope = FilesTestScope::forCompany($company);
        $db = $this->workerConnection();
        $tx = $this->app->make(OfficeFilesTransactionContext::class);
        ['drive' => $drive, 'root' => $root] = $tx->run($db, $scope,
            static fn (Connection $db): array => self::seedDrive($db, $company, 'crm-entity', 'crm_deal', $entity));

        $projection = $this->app->make(EntityAclProjectionRepository::class);
        $read = static fn (): object => $tx->run($db, $scope, static function (Connection $db) use ($root, $drive): object {
            $grant = $db->table('files.v_node_grants')->where('node_id', $root)->sole();
            $grant->source = $db->table('files.crm_entity_acl_entries')->where('drive_id', $drive)->sole();
            $grant->epoch = $db->table('files.v_drives')->where('id', $drive)->value('acl_sync_epoch');

            return $grant;
        });
        try {
            $projection->apply($scope, 'crm_deal', $entity, self::snapshot(1, $first));
            $initial = $read();
            self::assertTrue(Str::isUuid($initial->id, 7));
            self::assertSame($first, $initial->subject_id);
            self::assertSame('subtree', $initial->scope);
            self::assertSame('reader', $initial->role_key);
            $projection->apply($scope, 'crm_deal', $entity, self::snapshot(2, $second));
            $projection->apply($scope, 'crm_deal', $entity, self::snapshot(1, $first));
            $updated = $read();
            self::assertNotSame($initial->id, $updated->id);
            self::assertTrue(Str::isUuid($updated->id, 7));
            self::assertSame($second, $updated->subject_id);
            self::assertSame($second, $updated->source->subject_id);
            self::assertSame(2, (int) $updated->epoch);
        } finally {
            $tx->run($db, $scope, static function (Connection $db) use ($drive): void {
                $db->table('files.crm_entity_acl_entries')->where('drive_id', $drive)->delete();
                $db->table('files.v_drives')->where('id', $drive)->delete();
            });
        }
    }

    public function testOrgProjectionIgnoresAStaleUserEvent(): void
    {
        $company = (string) Str::uuid7();
        $user = (string) Str::uuid7();
        $scope = FilesTestScope::forCompany($company);
        $db = $this->workerConnection();
        $tx = $this->app->make(OfficeFilesTransactionContext::class);
        $projection = $this->app->make(OrgProjectionRepository::class);
        try {
            $projection->apply($scope, self::orgEvent($company, $user, 'org.user.deactivated', '2040-01-02T00:00:00Z'));
            $projection->apply($scope, self::orgEvent($company, $user, 'org.user.activated', '2040-01-01T00:00:00Z'));
            $active = $tx->run($db, $scope, static fn (Connection $db) =>
                $db->table('files.ref_org_users')->where('company_id', $company)->where('id', $user)->value('is_active'));
            self::assertFalse($active);
        } finally {
            $tx->run($db, $scope, static fn (Connection $db) =>
                $db->table('files.ref_org_users')->where('company_id', $company)->where('id', $user)->delete());
        }
    }

    public function testStorageGaugeClassifiesHeldBytesAndEnforcesOnlyTheActiveTotal(): void
    {
        $company = (string) Str::uuid7();
        $scope = FilesTestScope::forCompany($company);
        $tx = $this->app->make(OfficeFilesTransactionContext::class);
        $db = $this->runtimeConnection();
        ['drive' => $drive, 'blobs' => $blobs] = $tx->run($db, $scope, static function (Connection $db) use ($company): array {
            ['drive' => $drive, 'root' => $root] = self::seedDrive($db, $company);
            $node = (string) Str::uuid7();
            $file = (string) Str::uuid7();
            $activeBlob = (string) Str::uuid7();
            $heldBlob = (string) Str::uuid7();
            self::seedNode($db, $company, $drive, $node, $root, 'file');
            foreach ([$activeBlob => 256, $heldBlob => 2_147_483_648] as $id => $bytes) {
                $db->table('files.v_blobs')->insert([
                    'id' => $id, 'tenant_id' => $company, 'sha256' => hash('sha256', $id), 'size_bytes' => $bytes,
                    'scope_key' => $company, 'storage_key' => $id, 'status' => 'committed',
                ]);
            }
            $db->table('files.v_files')->insert(['id' => $file, 'tenant_id' => $company, 'node_id' => $node]);
            $db->table('files.v_file_revisions')->insert([
                'id' => (string) Str::uuid7(), 'tenant_id' => $company, 'file_id' => $file, 'number' => 1,
                'blob_id' => $heldBlob, 'sha256' => hash('sha256', $heldBlob), 'size_bytes' => 2_147_483_648,
                'original_name' => 'held.txt', 'status' => 'committed',
            ]);

            return ['drive' => $drive, 'blobs' => [$activeBlob, $heldBlob]];
        });
        $gauge = $this->app->make(PgStorageGaugeRepository::class);
        try {
            self::assertSame('2147483904', $gauge->sample($scope)->series()['storage.active_bytes']);
            $this->app->make(LegalHoldRepository::class)->place($scope, new LegalHoldPlacement($drive, 'drive', $drive, 'audit', null));
            self::assertSame(['storage.active_bytes' => '256', 'storage.legal_hold_bytes' => '2147483648'], $gauge->sample($scope)->series());
            $tx->run($db, $scope, static fn (Connection $db) => $gauge->assertUploadFits($db, $company, 1_073_741_568, '1'));
            $this->expectException(UploadRefusal::class);
            $this->expectExceptionMessage('quota_exceeded');
            $tx->run($db, $scope, static fn (Connection $db) => $gauge->assertUploadFits($db, $company, 1_073_741_569, '1'));
        } finally {
            $tx->run($db, $scope, static function (Connection $db) use ($drive, $blobs): void {
                $db->table('files.v_drives')->where('id', $drive)->delete();
                $db->table('files.v_blobs')->whereIn('id', $blobs)->delete();
            });
        }
    }

    private static function snapshot(int $epoch, string $user): EntityAclSnapshot
    {
        return EntityAclSnapshot::fromWire((object) [
            'entity_acl_epoch' => $epoch,
            'entries' => [(object) ['subject_type' => 'user', 'subject_id' => $user, 'role_key' => 'reader']],
        ], $epoch);
    }

    private static function orgEvent(string $company, string $user, string $type, string $time): EventEnvelope
    {
        return new EventEnvelope(
            eventId: (string) Str::uuid7(), eventType: $type, schemaVersion: 1, occurredAt: new DateTimeImmutable($time),
            producerCell: 'crm', routingScope: 'intra_account', accountId: FilesTestScope::COMPANY, scopeId: $company,
            originScopeType: 'company', originScopeId: $company, actorType: 'system', actorId: null, activeRoleId: null,
            orderingKey: $user, orderingSeq: 1, revision: 1, payloadSha256: 'jcs-sha256-v1:'.str_repeat('0', 64),
            traceparent: null, causationId: null, correlationId: null, payload: ['company_id' => $company, 'user_id' => $user],
        );
    }
}
