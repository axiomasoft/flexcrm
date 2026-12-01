<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Tests;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderClaim;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\RenderQueue;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\Repositories\CommitRenderedRevision;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\Repositories\PgRenderAdmission;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\Repositories\PgRenderJobs;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\Repositories\RenderLegalHoldRecorder;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\Repositories\VaultRenderDestinationRepository;
use FlexCrm\Modules\DocumentVault\Domain\Crypto\BlobDataKey;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Modules\DocumentVault\Tests\FilesTestScope;
use FlexCrm\Modules\DocumentVault\Tests\VaultAclDatabaseTestCase;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Vaulter\Drive\Actions\Files\IngestFileAction;
use Vaulter\Drive\Contracts\Deletion\DriveContext;
use Vaulter\Drive\Contracts\Deletion\NodeDeletionGuard;
use Vaulter\Drive\Data\Files\IngestFileInput;
use Vaulter\Drive\Exceptions\Nodes\NodeDeletionBlockedException;

#[Group('live-postgres')]
final class RenderLegalHoldTransactionTest extends VaultAclDatabaseTestCase
{
    public function testAdmissionQueuesOneJobForAnIdempotentRequest(): void
    {
        $scope = FilesTestScope::forCompany();
        $tx = $this->app->make(OfficeFilesTransactionContext::class);
        $config = $this->app->make('config');
        $runtime = $config->get('database.connections.pgsql');
        $this->seedPrincipal($tx, $this->workerConnection(), $scope);
        $config->set('database.connections.pgsql', $runtime);
        $this->app->make(DatabaseManager::class)->purge('pgsql');
        $db = $this->runtimeConnection();
        $job = (string) Str::uuid7();
        $envelope = 'admission-fixture:'.$job;
        $rollback = new RuntimeException('Roll back the admission fixture.');

        try {
            $tx->run($db, $scope, function (Connection $db) use ($scope, $job, $envelope, $config, $rollback): never {
                ['drive' => $drive, 'root' => $folder] = $this->seedDestination($db, $scope);
                $source = (string) Str::uuid7();
                self::seedNode($db, $scope->scopeId, $drive, $source, $folder, 'file');
                [$template, $version] = $this->seedTemplate($db, $scope, $source);
                $db->table('files.doc_templates')->where('company_id', $scope->scopeId)->where('id', $template)
                    ->update(['active_version_id' => $version]);
                $request = TemplateFixtures::request([
                    'template_code' => $template, 'target_drive_id' => $drive, 'target_folder_node_id' => $folder,
                    'idempotency_key' => 'jcs-sha256-v1:'.hash('sha256', $job),
                ]);
                $admission = $this->app->make(PgRenderAdmission::class);
                $receipt = $admission->append($db, $scope, $request, $job, $envelope, null);
                $replay = $admission->append($db, $scope, $request, (string) Str::uuid7(), $envelope, null);
                self::assertSame($job, $receipt->jobId);
                self::assertSame('queued', $receipt->status);
                self::assertEquals($receipt, $replay);
                self::assertSame(1, $db->table(PgRenderJobs::TABLE)->where('company_id', $scope->scopeId)
                    ->where('idempotency_key', $request->idempotencyKey)->count());

                $rows = $db->table($config->get('queue.connections.database.table'))
                    ->where('payload', 'like', '%'.$envelope.'%')->get();
                self::assertCount(1, $rows);
                $row = $rows->sole();
                self::assertStringEndsWith(':doc-render', $row->queue);
                $payload = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
                self::assertSame($envelope, $payload['data']['envelope']);
                self::assertSame(RenderQueue::TIMEOUT, $payload['timeout']);
                throw $rollback;
            });
        } catch (RuntimeException $failure) {
            self::assertSame($rollback, $failure);
        }
    }

    public function testHoldFailureRollsBackRevisionAndEventThenRetryCommitsAllThree(): void
    {
        $scope = FilesTestScope::forCompany();
        $tx = $this->app->make(OfficeFilesTransactionContext::class);
        $db = $this->runtimeConnection();
        $job = (string) Str::uuid7();
        $policy = TemplateFixtures::policy();
        ['drive' => $drive, 'root' => $folder] = $tx->run($db, $scope, function (Connection $db) use ($scope, $job, $policy): array {
            $destination = $this->seedDestination($db, $scope);
            $this->seedJob($db, $scope, $job, $destination['drive'], $destination['root'], $policy);

            return $destination;
        });

        $db = $this->workerConnection();
        $this->seedPrincipal($tx, $db, $scope);
        $worker = $this->app->make(PgRenderJobs::class);
        $claim = $worker->claim($scope, $job);
        self::assertInstanceOf(RenderClaim::class, $claim);
        self::assertNotNull($claim->hold);
        $destination = $this->app->make(VaultRenderDestinationRepository::class);
        [$context, $parent] = $tx->run($db, $scope, fn () => $destination->authorize($scope, $drive, $folder, $job));
        $name = $job.'.docx';
        $bytes = TemplateFixtures::docx('<w:p><w:r><w:t>Atomic fixture</w:t></w:r></w:p>');
        $mime = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $bytes);
        rewind($stream);
        try {
            $prepared = $this->app->make(IngestFileAction::class)->prepare($context, new IngestFileInput(
                storage: $context->drive, stream: $stream, originalName: $name, mimeType: $mime, into: $parent,
            ));
        } finally {
            fclose($stream);
        }

        $preparedStream = $prepared->staged->readStream();
        try {
            $digest = $prepared->facts->sha256;
            $tx->run($db, $scope, static function (Connection $db) use ($scope, $digest, $prepared): void {
                $db->table('files.v_blobs')->insertOrIgnore([
                    'id' => (string) Str::uuid7(), 'tenant_id' => $scope->scopeId, 'scope_key' => 'tenant:'.$scope->scopeId,
                    'dedup_scope' => 'tenant', 'disk' => 'vaulter_s3', 'storage_key' => 'fixture/'.$digest,
                    'status' => 'committed', 'storage_version' => 'fixture', 'etag' => $digest, 'sha256' => $digest,
                    'size_bytes' => $prepared->facts->size, 'committed_at' => now(), 'encryption_key_id' => 'fixture',
                    'wrapped_dek' => BlobDataKey::encode('fixture'),
                ]);
            });
            $commit = $this->app->make(CommitRenderedRevision::class);
            $failedHold = $this->createMock(RenderLegalHoldRecorder::class);
            $failedHold->expects(self::once())->method('place')->willReturnCallback(static function (
                Connection $db, ScopeContext $scope, RenderClaim $claim, string $revision,
            ): never {
                self::assertTrue($db->table('files.v_file_revisions')->where('tenant_id', $scope->scopeId)->where('id', $revision)->exists());
                throw new RuntimeException('simulated hold failure');
            });
            $failingCommit = $this->app->makeWith(CommitRenderedRevision::class, ['holds' => $failedHold]);
            try {
                $tx->run($db, $scope, fn (Connection $db) => $failingCommit->commit($db, $scope, $claim, $prepared, $preparedStream, $name, null));
                self::fail('The failed hold did not abort finalization.');
            } catch (RuntimeException $failure) {
                self::assertSame('simulated hold failure', $failure->getMessage());
            }
            $tx->run($db, $scope, function (Connection $db) use ($scope, $name, $job): void {
                self::assertFalse($db->table('files.v_nodes')->where('tenant_id', $scope->scopeId)->where('name', $name)->exists());
                self::assertSame('rendering', $db->table(PgRenderJobs::TABLE)->where('company_id', $scope->scopeId)->where('id', $job)->value('status'));
                self::assertSame(0, $this->events($db, $job));
            });
            $tx->run($db, $scope, fn (Connection $db) => $commit->commit($db, $scope, $claim, $prepared, $preparedStream, $name, null));
            $this->assertHeldReceipt($tx, $db, $scope, $job, $drive);
        } finally {
            fclose($preparedStream);
            $prepared->discard();
        }
    }

    private function seedJob(Connection $db, ScopeContext $scope, string $job, string $drive, string $folder, object $policy): void
    {
        [$template, $version] = $this->seedTemplate($db, $scope, $folder);
        $db->table(PgRenderJobs::TABLE)->insert([
            'id' => $job, 'company_id' => $scope->scopeId, 'template_id' => $template, 'template_version_id' => $version,
            'target_drive_id' => $drive, 'target_folder_node_id' => $folder, 'output_format' => 'docx',
            'idempotency_key' => 'jcs-sha256-v1:'.hash('sha256', $job), 'request_fingerprint' => hash('sha256', $job),
            'data_snapshot_jcs' => '{}', 'data_snapshot_sha256' => hash('sha256', '{}'),
            'legal_hold_policy_json' => json_encode($policy, JSON_THROW_ON_ERROR), 'requested_by_user_id' => $scope->actorId,
            'requested_active_role' => $scope->activeRoleId,
        ]);
    }

    /** @return array{drive: string, root: string} */
    private function seedDestination(Connection $db, ScopeContext $scope): array
    {
        $destination = self::seedDrive($db, $scope->scopeId);
        $db->table('files.v_drives')->where('id', $destination['drive'])->where('tenant_id', $scope->scopeId)
            ->update(['disk' => 'vaulter_s3']);
        $db->table('files.v_node_grants')->insert([
            'id' => (string) Str::uuid7(), 'tenant_id' => $scope->scopeId, 'node_id' => $destination['root'],
            'subject_type' => 'acc_role', 'subject_id' => $scope->activeRoleId, 'role_key' => 'writer',
            'role_version' => 1, 'scope' => 'subtree',
        ]);

        return $destination;
    }

    /** @return array{string,string} */
    private function seedTemplate(Connection $db, ScopeContext $scope, string $source): array
    {
        $template = (string) Str::uuid7();
        $version = (string) Str::uuid7();
        $db->table('files.doc_templates')->insert([
            'id' => $template, 'company_id' => $scope->scopeId, 'code' => $template, 'title' => 'Held render fixture',
            'engine' => 'ooxml_declarative', 'entity_scope' => 'test', 'created_by_user_id' => $scope->actorId,
        ]);
        $db->table('files.doc_template_versions')->insert([
            'id' => $version, 'company_id' => $scope->scopeId, 'template_id' => $template, 'version_no' => 1,
            'source_node_id' => $source, 'source_revision_id' => $version, 'source_blob_sha256' => hash('sha256', '{}'),
            'created_by_user_id' => $scope->actorId,
        ]);

        return [$template, $version];
    }

    private function seedPrincipal(OfficeFilesTransactionContext $tx, Connection $db, ScopeContext $scope): void
    {
        $tx->run($db, $scope, static function (Connection $db) use ($scope): void {
            $db->table('files.ref_org_companies')->insertOrIgnore(['company_id' => $scope->scopeId, 'id' => $scope->scopeId, 'synced_at' => now()]);
            $db->table('files.ref_org_users')->insertOrIgnore(['company_id' => $scope->scopeId, 'id' => $scope->actorId, 'synced_at' => now()]);
            $db->table('files.ref_acc_roles')->insertOrIgnore([
                'company_id' => $scope->scopeId, 'id' => $scope->activeRoleId, 'slug' => 'test', 'synced_at' => now(),
            ]);
        });
    }

    private function assertHeldReceipt(OfficeFilesTransactionContext $tx, Connection $db, ScopeContext $scope, string $job, string $drive): void
    {
        $tx->run($db, $scope, function (Connection $db) use ($scope, $job, $drive): void {
            $row = $db->table(PgRenderJobs::TABLE)->where('company_id', $scope->scopeId)->where('id', $job)->first();
            self::assertSame('completed', $row->status);
            self::assertSame("vaulter:{$row->output_node_id}:{$row->output_revision_id}:{$row->output_blob_ref}",
                PgRenderJobs::receipt($row)->vaulterRef);
            self::assertSame($row->output_revision_id, $db->table('files.doc_legal_holds')
                ->where('company_id', $scope->scopeId)->where('id', $row->output_legal_hold_id)->value('target_id'));
            self::assertSame(1, $this->events($db, $job));
            try {
                $this->app->make(NodeDeletionGuard::class)->assertCanDelete(
                    new DriveContext($scope->scopeId, $drive, [$row->output_node_id], 'revision.delete'),
                );
                self::fail('The held render can be deleted.');
            } catch (NodeDeletionBlockedException $failure) {
                self::assertSame(423, $failure->httpStatus());
                self::assertStringContainsString('legal_hold_active', $failure->getMessage());
            }
        });
    }

    private function events(Connection $db, string $job): int
    {
        return $db->table('integration.events')->where('event_type', 'files.render.completed')
            ->whereRaw("payload->>'render_job_id' = ?", [$job])->count();
    }
}
