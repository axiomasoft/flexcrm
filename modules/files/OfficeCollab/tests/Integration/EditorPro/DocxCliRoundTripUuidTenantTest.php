<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Tests\EditorPro;

use FlexChassis\Runtime\QueueContextBoundary;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Modules\DocumentVault\Tests\FilesTestScope;
use FlexCrm\Modules\OfficeCollab\Application\Exchange\Actions\QueueDocxExchangeAction;
use FlexCrm\Modules\OfficeCollab\Contracts\DocxExchangePort;
use FlexCrm\Modules\OfficeCollab\Domain\Exchange\DocxArtifactStore;
use FlexCrm\Modules\OfficeCollab\Domain\Exchange\DocxExchangeJobs;
use FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\DocxQueue;
use FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Repositories\EditorDocumentSession;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Drive\DriveHandle;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Enums\Operations\OperationKind;

require_once __DIR__.'/EditorProDatabaseTestCase.php';

final class DocxCliRoundTripUuidTenantTest extends EditorProDatabaseTestCase
{
    public function testSignedWorkerImportsThenExportsWithUuidTenantAndEncryptedCas(): void
    {
        $company = (string) Str::uuid7();
        $scope = FilesTestScope::forCompany($company, self::EDITOR);
        ['node' => $node] = $this->seedDocument($scope);
        $runtime = $this->runtimeConnection();
        $tx = $this->app->make(OfficeFilesTransactionContext::class);
        $converter = $this->app->make(DocxExchangePort::class);
        $version = new Process([(string) config('vaulter-editor-pro.node_binary'), '--version']);
        self::assertSame(0, $version->run());
        self::assertTrue(version_compare(ltrim(trim($version->getOutput()), 'v'), '26.13.1', '>='));
        $libraries = new Process(['/sbin/ldconfig', '-p']);
        self::assertSame(0, $libraries->run());
        self::assertStringContainsString('libatomic.so.1', $libraries->getOutput());

        $importText = 'Imported through the signed DOCX worker';
        $fixture = $converter->export((string) Str::uuid7(), ['type' => 'doc', 'content' => [[
            'type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $importText]],
        ]]]);
        $envelopes = [];
        $runtime->listen(static function (QueryExecuted $query) use (&$envelopes): void {
            foreach ($query->bindings as $binding) {
                if (is_string($binding) && str_contains($binding, '"displayName":"'.DocxQueue::TYPE.'"')) {
                    $job = json_decode($binding, true, flags: JSON_THROW_ON_ERROR);
                    self::assertSame(QueueContextBoundary::JOB, $job['job']);
                    $envelopes[] = $job['data']['envelope'];
                }
            }
        });

        $queue = $this->app->make(QueueDocxExchangeAction::class);
        $actor = $this->actor();
        $import = $queue->execute($scope, $actor, $node, 'import-fixture', $fixture);
        $replayed = $queue->execute($scope, $actor, $node, 'import-fixture', $fixture);
        self::assertSame($import->id, $replayed->id);
        self::assertCount(1, $envelopes);
        $this->runAsWorker($envelopes[0]);

        $jobs = $this->app->make(DocxExchangeJobs::class);
        $artifacts = $this->app->make(DocxArtifactStore::class);
        $imported = $jobs->status($scope, $actor, $node, $import->id);
        self::assertSame('preview_ready', $imported->state);
        self::assertNotNull($imported->output);
        $preview = json_decode($artifacts->read($scope, $imported->output), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($importText, $preview['content'][0]['content'][0]['text']);

        $documents = $this->app->make(DocumentsManager::class);
        $this->app->make(EditorDocumentSession::class)->run($scope, $actor, $node, Ability::Edit, OperationKind::Mutation,
            static function (Connection $db, DriveHandle $drive) use ($documents, $node, $preview, $imported): void {
                $saved = $documents->in($drive)->update($node, $preview, $imported->position);
                self::assertGreaterThan($imported->position, $saved->stateVersion);
            });

        $export = $queue->execute($scope, $actor, $node, 'export-fixture', null);
        self::assertCount(2, $envelopes);
        $this->runAsWorker($envelopes[1]);
        $exported = $jobs->status($scope, $actor, $node, $export->id);
        self::assertSame('completed', $exported->state);
        self::assertNotNull($exported->output);
        $roundTrip = $converter->import($export->id, $artifacts->read($scope, $exported->output));
        self::assertSame($importText, $roundTrip['content'][0]['content'][0]['text']);

        $runtime = $this->runtimeConnection();
        $tx->run($runtime, $scope, static function ($db) use ($company, $imported, $exported): void {
            foreach ([$imported, $exported] as $entry) {
                $row = $db->table('files.v_document_exchange_jobs')->where('id', $entry->id)->first();
                self::assertSame($company, $row->tenant_id);
                self::assertSame('uuid', $db->table('files.v_document_exchange_jobs')->where('id', $entry->id)
                    ->selectRaw('pg_catalog.pg_typeof(tenant_id)::text AS tenant_type')->first()->tenant_type);
                $blob = $db->table('files.v_blobs')->where('id', $entry->output)->first();
                self::assertSame('committed', $blob->status);
                self::assertSame('vaulter_s3', $blob->disk);
                self::assertStringStartsWith('files-v1:', $blob->wrapped_dek);
                self::assertNotEmpty($blob->storage_version);
                self::assertSame(1, $db->table('files.v_blob_references')->where('blob_id', $entry->output)
                    ->where('owner_type', 'editor_pro.docx_output')->where('reference_key', $entry->id)->count());
            }
        });
    }

    private function runAsWorker(string $envelope): void
    {
        $config = $this->app->make('config');
        $runtime = $config->get('database.connections.pgsql');
        try {
            $worker = $this->workerConnection();
            self::assertSame('office_files_worker', $worker->scalar('SELECT current_user'));
            $this->app->make(QueueContextBoundary::class)->run($envelope);
            self::assertSame(0, $worker->transactionLevel());
        } finally {
            $config->set('database.connections.pgsql', $runtime);
            $this->app->make(DatabaseManager::class)->purge('pgsql');
        }
    }
}
