<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Tests;

use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Modules\DocumentVault\Tests\FilesTestScope;
use FlexCrm\Modules\DocumentVault\Tests\VaultAclDatabaseTestCase;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\PermissionScope;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\PermissionVersionsRepository;
use FlexCrm\Modules\OfficeCollab\Infrastructure\Persistence\Schema\CollaborationTables;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use Vaulter\Collaboration\Revocation\PermissionVersions;

final class CollabRlsIsolationTest extends VaultAclDatabaseTestCase
{
    public function testRuntimeCannotReadAnotherCompanysRowsInAnyCollaborationTable(): void
    {
        $db = $this->runtimeConnection();
        $transaction = $this->app->make(OfficeFilesTransactionContext::class);
        $versions = $this->app->make(PermissionVersionsRepository::class);
        $company = (string) Str::uuid7();
        $other = (string) Str::uuid7();

        $transaction->run($db, FilesTestScope::forCompany($company), function (Connection $scoped) use ($company, $versions): void {
            $this->seedCollaboration($scoped, $company);
            self::assertSame(1, $versions->bump($scoped, $company, PermissionScope::forVector('global'))->version);
            foreach (CollaborationTables::TABLES as $table) {
                self::assertSame(1, $scoped->table('files.'.$table)->count(), $table);
            }
        });
        $transaction->run($db, FilesTestScope::forCompany($other), static function (Connection $scoped) use ($other, $versions): void {
            foreach (CollaborationTables::TABLES as $table) {
                self::assertSame(0, $scoped->table('files.'.$table)->count(), $table);
            }
            self::assertSame(1, $versions->bump($scoped, $other, PermissionScope::forVector('global'))->version);
        });
    }

    public function testUpstreamReadsTheLiteralGlobalKeyAfterScopedWrites(): void
    {
        $db = $this->runtimeConnection();
        $transaction = $this->app->make(OfficeFilesTransactionContext::class);
        $writes = $this->app->make(PermissionVersionsRepository::class);
        $reads = $this->app->make(PermissionVersions::class);
        $first = (string) Str::uuid7();
        $second = (string) Str::uuid7();

        foreach ([[$first, 0, 2], [$second, 0, 1], [$first, 2, 3]] as [$company, $before, $after]) {
            $transaction->run($db, FilesTestScope::forCompany($company), static function (Connection $scoped) use ($writes, $reads, $company, $before, $after): void {
                self::assertSame($before, $reads->of('global'));
                for ($version = $before + 1; $version <= $after; $version++) {
                    self::assertSame($version, $writes->bump($scoped, $company, PermissionScope::forVector('global'))->version);
                }
                self::assertSame($after, $reads->current((string) Str::uuid7())->global);
            });
        }
    }

    private function seedCollaboration(Connection $db, string $company): void
    {
        ['drive' => $drive, 'root' => $root] = self::seedDrive($db, $company);
        $node = (string) Str::uuid7();
        self::seedNode($db, $company, $drive, $node, $root, 'document');
        $document = (string) Str::uuid7();
        $db->table('files.v_documents')->insert([
            'id' => $document, 'tenant_id' => $company, 'node_id' => $node, 'type' => 'vaulter/rich-text',
            'schema_version' => 1, 'write_mode' => 'journal',
        ]);
        $room = ['document_id' => $document, 'generation' => 0];
        $db->table('files.v_collaboration_heads')->insert($room + ['profile' => 'strict']);
        $update = $room + ['update_id' => (string) Str::uuid7(), 'seq' => 1, 'sha256' => hash('sha256', 'test')];
        $db->table('files.v_collaboration_updates')->insert($update + ['payload' => base64_encode('test')]);
        $db->table('files.v_collaboration_receipts')->insert($update);
        $db->table('files.v_collaboration_client_ids')->insert($room + [
            'tenant_id' => $company, 'client_id' => 2147483648, 'writer_kind' => 'browser',
            'effective_subject' => hash('sha256', FilesTestScope::ACTOR), 'session_id' => (string) Str::uuid7(),
        ]);
        $db->table('files.v_collaboration_commands')->insert($room + [
            'id' => (string) Str::uuid7(), 'tenant_id' => $company, 'project_scope' => 'project',
            'effective_subject' => hash('sha256', FilesTestScope::ACTOR), 'resource_id' => $node,
            'command_id' => (string) Str::uuid7(), 'proposal_id' => (string) Str::uuid7(),
            'proposal_digest' => str_repeat('d', 32), 'fingerprint' => str_repeat('f', 32),
            'schema_version' => 1, 'read_position' => 0, 'intent' => '{"operation":"fixture"}',
            'registered_at' => now(), 'replay_until' => now()->addMinute(),
        ]);
    }
}
