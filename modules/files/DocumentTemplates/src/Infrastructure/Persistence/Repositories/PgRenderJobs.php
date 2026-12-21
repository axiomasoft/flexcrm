<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\DocumentTemplates\Contracts\LegalHoldPolicyDto;
use FlexCrm\Modules\DocumentTemplates\Contracts\RenderReceiptDto;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderClaim;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderJobStore;
use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateEngine;
use FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateVersion;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\RenderQueue;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use LogicException;

final readonly class PgRenderJobs implements RenderJobStore
{
    public const string TABLE = 'files.doc_render_jobs';

    public function __construct(
        private DatabaseManager $database,
        private OfficeFilesTransactionContext $transaction,
        private JcsCanonicalizer $jcs,
    ) {}

    public function status(ScopeContext $scope, string $job): RenderReceiptDto
    {
        return $this->transaction->run($this->database->connection('pgsql'), $scope, function (Connection $db) use ($scope, $job): RenderReceiptDto {
            $row = self::forPrincipal($db, $scope)->where('id', $job)->first();

            return self::receipt($row ?? throw DocumentTemplatesProblems::fromCode('render_job_not_found', 404));
        });
    }

    public function claim(ScopeContext $scope, string $job): ?RenderClaim
    {
        $db = $this->database->connection('pgsql');
        if ($db->getConfig('username') !== 'office_files_worker' || $db->transactionLevel() !== 0
            || $db->scalar("SELECT session_user = 'office_files_worker' AND current_user = session_user", [], false) !== true) {
            throw new LogicException('Document rendering requires an idle Files worker.');
        }

        return $this->transaction->run($db, $scope, function (Connection $tx) use ($scope, $job): ?RenderClaim {
            $query = self::forPrincipal($tx, $scope)->where('id', $job);
            $row = (clone $query)->lock('FOR UPDATE SKIP LOCKED')->first();
            if ($row === null && (clone $query)->whereIn('status', ['queued', 'rendering'])->exists()) {
                throw DocumentTemplatesProblems::fromCode('render_lease_busy', 503);
            }
            if ($row === null || !in_array($row->status, ['queued', 'rendering'], true)) {
                return null;
            }
            $lease = (string) Str::uuid7();
            $seconds = RenderQueue::LEASE;
            $changed = $query->where(static fn (Builder $states) => $states->where('status', 'queued')
                ->orWhereRaw("status = 'rendering' AND lease_until <= clock_timestamp()"))->update([
                'status' => 'rendering', 'lease_token' => $lease,
                'lease_until' => $tx->raw("clock_timestamp() + interval '{$seconds} seconds'"),
                'started_at' => $tx->raw('clock_timestamp()'),
            ]);
            if ($changed !== 1) {
                throw DocumentTemplatesProblems::fromCode('render_lease_busy', 503);
            }
            $version = $tx->table('files.doc_template_versions as v')->join('files.doc_templates as t', static fn ($join) =>
                $join->on('t.id', 'v.template_id')->on('t.company_id', 'v.company_id'))
                ->where('v.company_id', $scope->scopeId)->where('v.id', $row->template_version_id)
                ->first(['v.*', 't.engine', 't.code']);
            $snapshot = $this->jcs->canonicalize($row->data_snapshot_jcs, zeroFloat: true);
            if ($version === null || !hash_equals($row->data_snapshot_sha256, hash('sha256', $snapshot))) {
                throw new LogicException('Stored render input failed its integrity check.');
            }

            return new RenderClaim($job, $lease, self::version($version), $row->target_drive_id,
                $row->target_folder_node_id, $row->output_format, $snapshot, $row->legal_hold_policy_json === null ? null
                    : LegalHoldPolicyDto::fromObject(json_decode($row->legal_hold_policy_json, flags: JSON_THROW_ON_ERROR)));
        });
    }

    public function fail(ScopeContext $scope, RenderClaim $claim, string $problem): void
    {
        $this->transaction->run($this->database->connection('pgsql'), $scope, static function (Connection $db) use ($scope, $claim, $problem): void {
            if (self::leased($db, $scope, $claim)->update([
                'status' => 'failed', 'lease_token' => null, 'lease_until' => null, 'error_code' => $problem,
                'finished_at' => $db->raw('clock_timestamp()'),
            ]) !== 1) {
                throw DocumentTemplatesProblems::fromCode('render_lease_expired', 409);
            }
        });
    }

    public static function leased(Connection $db, ScopeContext $scope, RenderClaim $claim): Builder
    {
        return self::forPrincipal($db, $scope)->where('id', $claim->id)->where('status', 'rendering')
            ->where('lease_token', $claim->lease)->whereRaw('lease_until > clock_timestamp()');
    }

    public static function forPrincipal(Connection $db, ScopeContext $scope): Builder
    {
        return $db->table(self::TABLE)->where('company_id', $scope->scopeId)
            ->where('requested_by_user_id', $scope->actorId)->where('requested_active_role', $scope->activeRoleId);
    }

    public function findCompletedForSeal(Connection $db, ScopeContext $scope, string $job, bool $lock = false): ?object
    {
        $query = self::forPrincipal($db, $scope)
            ->where('id', $job)
            ->where('status', 'completed')
            ->whereNotNull('output_node_id')
            ->whereNotNull('output_revision_id')
            ->whereNotNull('output_sha256');
        if ($lock) {
            $query->lock('FOR UPDATE NOWAIT');
        }

        return $query->first();
    }

    public function findCompletedByRevision(Connection $db, ScopeContext $scope, string $nodeId, string $revisionId, bool $lock = false): ?object
    {
        $query = $db->table(self::TABLE)
            ->where('company_id', $scope->scopeId)
            ->where('status', 'completed')
            ->where('output_node_id', $nodeId)
            ->where('output_revision_id', $revisionId)
            ->whereNotNull('output_sha256');
        if ($lock) {
            $query->lock('FOR SHARE NOWAIT');
        }

        return $query->first();
    }

    public static function version(object $row): TemplateVersion
    {
        return new TemplateVersion($row->id, $row->template_id, $row->code, TemplateEngine::from($row->engine),
            $row->source_node_id, $row->source_revision_id, $row->source_blob_sha256);
    }

    public static function receipt(object $row): RenderReceiptDto
    {
        return new RenderReceiptDto(
            $row->id, $row->status,
            $row->status === 'completed' ? "vaulter:{$row->output_node_id}:{$row->output_revision_id}:{$row->output_blob_ref}" : null,
            $row->output_legal_hold_id, $row->output_sha256, $row->output_size_bytes === null ? null : (int) $row->output_size_bytes,
            $row->error_code,
        );
    }
}
