<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderClaim;
use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\Repositories\VaulterUploadScanRepository;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use LogicException;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Actions\Files\IngestFileAction;
use Vaulter\Drive\Data\Files\IngestFileInput;
use Vaulter\Drive\Uploads\PreparedUpload;

final readonly class CommitRenderedRevision
{
    public function __construct(
        private VaulterDatabase $vaulter,
        private IngestFileAction $ingest,
        private VaultRenderDestinationRepository $destination,
        private VaulterUploadScanRepository $scans,
        private RenderLegalHoldRecorder $holds,
        private OutboxWriter $outbox = new OutboxWriter(rejectFloats: true),
    ) {}

    /** @param resource $stream */
    public function commit(
        Connection $db, ScopeContext $scope, RenderClaim $claim, PreparedUpload $prepared, mixed $stream, string $name, ?string $limit,
    ): void {
        if ($db->transactionLevel() < 1 || $this->vaulter->connection() !== $db) {
            throw new LogicException('Render finalization requires the shared Vaulter transaction.');
        }
        $query = PgRenderJobs::leased($db, $scope, $claim);
        $job = (clone $query)->lockForUpdate()->first();
        if ($job === null) {
            throw DocumentTemplatesProblems::fromCode('render_lease_expired', 409);
        }
        [$drive, $folder] = $this->destination->authorize($scope, $claim->drive, $claim->folder, $claim->id);
        $this->destination->assertFits($db, $scope->scopeId, $limit);
        $facts = $prepared->facts;
        $output = $this->vaulter->write(fn () => $this->ingest->receipt($drive, new IngestFileInput(
            storage: $drive->drive, stream: $stream, originalName: $name, mimeType: $facts->detectedMimeType, into: $folder,
            name: $name, prepared: $prepared, declaredMimeType: $facts->declaredMimeType,
        )));
        $revision = $output->revision;
        $this->scans->record($revision, $facts->sha256, $facts->size);
        $hold = $this->holds->place($db, $scope, $claim, (string) $revision->id);
        if ($query->update([
            'status' => 'completed', 'lease_token' => null, 'lease_until' => null, 'finished_at' => $db->raw('clock_timestamp()'),
            'output_node_id' => $output->node->id, 'output_revision_id' => $revision->id, 'output_blob_ref' => $revision->blob_id,
            'output_sha256' => $facts->sha256, 'output_size_bytes' => $facts->size, 'output_legal_hold_id' => $hold,
        ]) !== 1) {
            throw DocumentTemplatesProblems::fromCode('render_lease_expired', 409);
        }

        $node = (string) $output->node->id;
        $event = $this->outbox->buildEnvelope(
            eventId: (string) Str::uuid7(), eventType: 'files.render.completed', producerCell: 'files', routingScope: 'intra_account',
            accountId: $scope->accountId, scopeId: $scope->scopeId, originScopeType: 'company', originScopeId: $scope->scopeId,
            actorType: 'human', actorId: $scope->actorId, activeRoleId: $scope->activeRoleId,
            orderingKey: 'files:node:'.$node, orderingSeq: 1, revision: 1, traceparent: $job->traceparent,
            payload: [
                'render_job_id' => $claim->id, 'source_entity_type' => $job->source_entity_type, 'source_entity_id' => $job->source_entity_id,
                'vaulter_ref' => "vaulter:{$node}:{$revision->id}:{$revision->blob_id}", 'sha256' => $facts->sha256,
                'bytes_size' => $facts->size, 'legal_hold_id' => $hold,
                'hold_until' => $hold === null ? null : $claim->hold?->holdUntil?->format(DATE_ATOM),
            ],
        );
        if ($this->outbox->write($db, $event, ['crm', 'comms'])->eventId !== $event->eventId) {
            throw new LogicException('Render outbox receipt did not match the committed event.');
        }
    }
}
