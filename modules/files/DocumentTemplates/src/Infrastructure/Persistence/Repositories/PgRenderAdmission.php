<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentTemplates\Contracts\RenderReceiptDto;
use FlexCrm\Modules\DocumentTemplates\Contracts\RenderRequestDto;
use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\RenderQueue;
use Illuminate\Database\Connection;

final readonly class PgRenderAdmission
{
    public function __construct(private VaultRenderDestinationRepository $destination, private RenderQueue $queue) {}

    public function append(
        Connection $db,
        ScopeContext $scope,
        RenderRequestDto $request,
        string $job,
        string $envelope,
        ?string $limit,
        ?string $trace = null,
    ): RenderReceiptDto {
        $this->destination->authorize($scope, $request->drive, $request->folder, $job);
        if ($db->scalar('SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))',
            ['files:render:'.$scope->scopeId.':'.$request->idempotencyKey], false) !== true) {
            throw DocumentTemplatesProblems::fromCode('render_admission_busy', 409);
        }
        $existing = $db->table(PgRenderJobs::TABLE)->where('company_id', $scope->scopeId)
            ->where('idempotency_key', $request->idempotencyKey)->first();
        if ($existing !== null) {
            if ($existing->requested_by_user_id !== $scope->actorId || $existing->requested_active_role !== $scope->activeRoleId
                || !hash_equals($existing->request_fingerprint, $request->fingerprint)) {
                throw DocumentTemplatesProblems::fromCode('render_idempotency_conflict', 409);
            }

            return PgRenderJobs::receipt($existing);
        }

        $template = $db->table('files.doc_templates as t')->join('files.doc_template_versions as v', static fn ($join) =>
            $join->on('v.id', 't.active_version_id')->on('v.company_id', 't.company_id')->on('v.template_id', 't.id'))
            ->where('t.company_id', $scope->scopeId)->where('t.is_active', true)
            ->where($request->templateIsId ? 't.id' : 't.code', $request->template)
            ->first(['t.id', 't.engine', 'v.id as version', 'v.source_node_id']);
        if ($template === null) {
            throw DocumentTemplatesProblems::fromCode('template_not_found', 404);
        }
        if ($request->format === 'docx' && $template->engine !== 'ooxml_declarative') {
            throw DocumentTemplatesProblems::fromCode('unsupported_render_format');
        }
        $this->destination->authorizeSource($scope, $template->source_node_id, $job);
        $this->destination->assertFits($db, $scope->scopeId, $limit);
        $db->table(PgRenderJobs::TABLE)->insert([
            'id' => $job, 'company_id' => $scope->scopeId, 'template_id' => $template->id, 'template_version_id' => $template->version,
            'target_drive_id' => $request->drive, 'target_folder_node_id' => $request->folder, 'output_format' => $request->format,
            'idempotency_key' => $request->idempotencyKey, 'request_fingerprint' => $request->fingerprint,
            'source_entity_type' => $request->sourceType, 'source_entity_id' => $request->sourceId,
            'data_snapshot_jcs' => $request->snapshot, 'data_snapshot_sha256' => $request->snapshotSha256,
            'legal_hold_policy_json' => $request->legalHoldPolicy === null ? null : json_encode($request->legalHoldPolicy->fields(), JSON_THROW_ON_ERROR),
            'requested_by_user_id' => $scope->actorId, 'requested_active_role' => $scope->activeRoleId, 'traceparent' => $trace,
        ]);
        $this->queue->push($db, $envelope);

        return new RenderReceiptDto($job, 'queued');
    }
}
