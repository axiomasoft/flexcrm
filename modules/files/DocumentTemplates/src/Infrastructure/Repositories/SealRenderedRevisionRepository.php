<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Infrastructure\Repositories;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\SealRenderedRevisionInput;
use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\Repositories\PgRenderJobs;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;

final readonly class SealRenderedRevisionRepository
{
    private const string SEAL_PREFIX = 'signing_seal:';

    public function __construct(
        private DatabaseManager $database,
        private OfficeFilesTransactionContext $transaction,
        private PgRenderJobs $jobs,
        private JcsCanonicalizer $jcs,
    ) {}

    /**
     * @return array{nodeId: string, revisionKind: 'file'|'document', revisionRef: string, digest: string, state: 'sealed'}
     */
    #[\NoDiscard]
    public function seal(ScopeContext $scope, SealRenderedRevisionInput $input, string $idempotencyKey): array
    {
        $keyHash = hash('sha256', $idempotencyKey);
        $fingerprint = hash('sha256', $this->jcs->canonicalizeValue([
            'job' => strtolower($input->job),
            'renderVersion' => $input->renderVersion,
            'digest' => $input->digest,
            'retentionClass' => $input->retentionClass,
        ], zeroFloat: true));

        return $this->transaction->run(
            $this->database->connection('pgsql'),
            $scope,
            function (Connection $db) use ($scope, $input, $idempotencyKey, $keyHash, $fingerprint): array {
                $db->statement("SET LOCAL lock_timeout = '1ms'");
                if ($db->scalar(
                    'SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))',
                    ['files:seal:'.$scope->scopeId.':'.$idempotencyKey],
                    false,
                ) !== true) {
                    throw DocumentTemplatesProblems::fromCode('seal_in_progress', 409);
                }

                // Check idempotency key replay or conflict across active legal holds in this company.
                $byKey = $db->table('files.doc_legal_holds')
                    ->where('company_id', $scope->scopeId)
                    ->where('case_reference', 'like', self::SEAL_PREFIX.'%:'.$keyHash.':%')
                    ->whereNull('released_at')
                    ->first(['target_id', 'case_reference']);
                if ($byKey !== null) {
                    $parts = explode(':', (string) $byKey->case_reference);
                    if (($parts[1] ?? null) !== strtolower($input->job) || ($parts[3] ?? null) !== $fingerprint) {
                        throw DocumentTemplatesProblems::fromCode('idempotency_conflict', 409);
                    }
                    $replayedJob = $this->jobs->findCompletedForSeal($db, $scope, $input->job, lock: false)
                        ?? throw DocumentTemplatesProblems::fromCode('render_job_not_found', 404);

                    return self::sealedPayload($db, $scope, $replayedJob);
                }

                $job = $this->jobs->findCompletedForSeal($db, $scope, $input->job, lock: true);
                if ($job === null) {
                    throw DocumentTemplatesProblems::fromCode('render_job_not_found', 404);
                }

                $storedDigest = strtolower((string) $job->output_sha256);
                if (!hash_equals($storedDigest, $input->digest)) {
                    throw DocumentTemplatesProblems::fromCode('digest_mismatch', 409);
                }

                $node = $db->table('files.v_nodes')
                    ->where('tenant_id', $scope->scopeId)
                    ->where('id', $job->output_node_id)
                    ->whereNull('trashed_at')
                    ->lock('FOR SHARE NOWAIT')
                    ->first(['id', 'kind', 'drive_id']);
                if ($node === null || !in_array($node->kind, ['file', 'document'], true)) {
                    throw DocumentTemplatesProblems::fromCode('render_output_not_found', 404);
                }

                $isFile = $node->kind === 'file';
                $revTable = $isFile ? 'files.v_file_revisions' : 'files.v_document_revisions';
                $versionCol = $isFile ? 'revision_number' : 'state_version';
                $revision = $db->table($revTable)
                    ->where('tenant_id', $scope->scopeId)
                    ->where('id', $job->output_revision_id)
                    ->lock('FOR UPDATE NOWAIT')
                    ->first(['id', $versionCol, 'keep_forever', 'status']);
                if ($revision === null || !in_array($revision->status, ['committed', 'superseded'], true)) {
                    throw DocumentTemplatesProblems::fromCode('render_revision_not_found', 404);
                }
                if ((int) $revision->{$versionCol} !== $input->renderVersion) {
                    throw DocumentTemplatesProblems::fromCode('render_version_conflict', 409);
                }

                if ($revision->keep_forever !== true) {
                    $updated = $db->table($revTable)
                        ->where('tenant_id', $scope->scopeId)
                        ->where('id', $job->output_revision_id)
                        ->update(['keep_forever' => true]);
                    if ($updated !== 1) {
                        throw DocumentTemplatesProblems::fromCode('seal_conflict', 409);
                    }
                }

                $existingHold = $db->table('files.doc_legal_holds')
                    ->where('company_id', $scope->scopeId)
                    ->where('target_type', 'file_revision')
                    ->where('target_id', $job->output_revision_id)
                    ->where('case_reference', 'like', self::SEAL_PREFIX.strtolower($input->job).':%')
                    ->whereNull('released_at')
                    ->exists();
                if (!$existingHold) {
                    $db->table('files.doc_legal_holds')->insert([
                        'id' => (string) Str::uuid7(),
                        'company_id' => $scope->scopeId,
                        'drive_id' => $node->drive_id,
                        'target_type' => 'file_revision',
                        'target_id' => $job->output_revision_id,
                        'basis_code' => $input->basisCode(),
                        'reporting_year' => (int) gmdate('Y'),
                        'retention_years' => null,
                        'hold_until' => null,
                        'placed_by_user_id' => $scope->actorId,
                        'case_reference' => self::SEAL_PREFIX.strtolower($input->job).':'.$keyHash.':'.$fingerprint,
                    ]);
                }

                return [
                    'nodeId' => (string) $node->id,
                    'revisionKind' => $node->kind,
                    'revisionRef' => (string) $revision->id,
                    'digest' => $storedDigest,
                    'state' => 'sealed',
                ];
            },
        );
    }

    /**
     * Authoritative read used by Workflows over Wire before writing a signing envelope.
     *
     * @return array{nodeId: string, revisionKind: 'file'|'document', revisionRef: string, digest: string, holdState: 'held'}
     */
    #[\NoDiscard]
    public function readSealed(
        ScopeContext $scope,
        string $nodeId,
        string $revisionKind,
        string $revisionRef,
        string $digest,
    ): array {
        return $this->transaction->run(
            $this->database->connection('pgsql'),
            $scope,
            function (Connection $db) use ($scope, $nodeId, $revisionKind, $revisionRef, $digest): array {
                $job = $this->jobs->findCompletedByRevision($db, $scope, $nodeId, $revisionRef, lock: false);
                if ($job === null) {
                    throw DocumentTemplatesProblems::fromCode('sealed_revision_not_found', 404);
                }

                $node = $db->table('files.v_nodes')
                    ->where('tenant_id', $scope->scopeId)
                    ->where('id', $nodeId)
                    ->whereNull('trashed_at')
                    ->first(['id', 'kind']);
                if ($node === null || !in_array($node->kind, ['file', 'document'], true)) {
                    throw DocumentTemplatesProblems::fromCode('sealed_revision_not_found', 404);
                }

                $revTable = $node->kind === 'file' ? 'files.v_file_revisions' : 'files.v_document_revisions';
                $revision = $db->table($revTable)
                    ->where('tenant_id', $scope->scopeId)
                    ->where('id', $revisionRef)
                    ->first(['id', 'keep_forever', 'status']);
                $hasHold = $db->table('files.doc_legal_holds')
                    ->where('company_id', $scope->scopeId)
                    ->where('target_type', 'file_revision')
                    ->where('target_id', $revisionRef)
                    ->whereNull('released_at')
                    ->exists();
                if ($revision === null || $revision->keep_forever !== true || !$hasHold
                    || !in_array($revision->status, ['committed', 'superseded'], true)) {
                    throw DocumentTemplatesProblems::fromCode('sealed_revision_not_found', 404);
                }

                $storedDigest = strtolower((string) $job->output_sha256);
                if ($node->kind !== $revisionKind || !hash_equals($storedDigest, $digest)) {
                    throw DocumentTemplatesProblems::fromCode('sealed_revision_mismatch', 409);
                }

                return [
                    'nodeId' => (string) $node->id,
                    'revisionKind' => $node->kind,
                    'revisionRef' => (string) $revision->id,
                    'digest' => $storedDigest,
                    'holdState' => 'held',
                ];
            },
        );
    }

    /**
     * Reads up to 50 sealed candidate artifacts for the signing safe without joining CRM tables.
     *
     * @return list<array{artifactId: string, nodeId: string, revisionKind: 'file'|'document', revisionRef: string, sourceDigest: string, issuedAt: string, hold: bool, state: 'sealed'|'held'}>
     */
    #[\NoDiscard]
    public function listSafeCandidates(
        ScopeContext $scope,
        ?string $state,
        ?string $from,
        ?string $until,
        ?string $afterIssuedAt,
        ?string $afterId,
        int $limit = 50,
    ): array {
        $bounded = max(1, min(50, $limit));

        return $this->transaction->run(
            $this->database->connection('pgsql'),
            $scope,
            static function (Connection $db) use ($scope, $state, $from, $until, $afterIssuedAt, $afterId, $bounded): array {
                $query = $db->table('files.doc_render_jobs as j')
                    ->join('files.v_nodes as n', static fn ($join) => $join
                        ->on('n.tenant_id', '=', 'j.company_id')
                        ->on('n.id', '=', 'j.output_node_id'))
                    ->join('files.doc_legal_holds as h', static fn ($join) => $join
                        ->on('h.company_id', '=', 'j.company_id')
                        ->on('h.target_id', '=', 'j.output_revision_id'))
                    ->where('j.company_id', $scope->scopeId)
                    ->where('j.status', 'completed')
                    ->whereNull('n.trashed_at')
                    ->where('h.target_type', 'file_revision')
                    ->whereNull('h.released_at')
                    ->where('h.case_reference', 'like', self::SEAL_PREFIX.'%')
                    ->whereNotNull('j.output_revision_id')
                    ->whereNotNull('j.output_sha256');

                if ($from !== null) {
                    $query->where('j.finished_at', '>=', $from);
                }
                if ($until !== null) {
                    $query->where('j.finished_at', '<=', $until);
                }
                if ($afterIssuedAt !== null && $afterId !== null) {
                    $query->whereRaw('(j.finished_at, j.id) < (?, ?::uuid)', [$afterIssuedAt, $afterId]);
                }
                if ($state === 'held') {
                    $query->whereNotNull('h.id');
                }

                $rows = $query
                    ->select([
                        'j.id as artifact_id',
                        'j.output_node_id as node_id',
                        'n.kind as revision_kind',
                        'j.output_revision_id as revision_ref',
                        'j.output_sha256 as source_digest',
                        'j.finished_at as issued_at',
                        'h.id as hold_id',
                    ])
                    ->orderByDesc('j.finished_at')
                    ->orderByDesc('j.id')
                    ->limit($bounded)
                    ->get();

                $items = [];
                foreach ($rows as $row) {
                    if (!in_array($row->revision_kind, ['file', 'document'], true)) {
                        continue;
                    }
                    $items[] = [
                        'artifactId' => (string) $row->artifact_id,
                        'nodeId' => (string) $row->node_id,
                        'revisionKind' => $row->revision_kind,
                        'revisionRef' => (string) $row->revision_ref,
                        'sourceDigest' => strtolower((string) $row->source_digest),
                        'issuedAt' => (string) $row->issued_at,
                        'hold' => $row->hold_id !== null,
                        'state' => $state === 'held' ? 'held' : 'sealed',
                    ];
                }

                return $items;
            },
        );
    }

    /**
     * @return array{artifactId: string, nodeId: string, revisionKind: 'file'|'document', revisionRef: string, sourceDigest: string, issuedAt: string, hold: bool, state: 'sealed'}|null
     */
    #[\NoDiscard]
    public function findSafeArtifact(ScopeContext $scope, string $artifactId): ?array
    {
        return $this->transaction->run(
            $this->database->connection('pgsql'),
            $scope,
            static function (Connection $db) use ($scope, $artifactId): ?array {
                $row = $db->table('files.doc_render_jobs as j')
                    ->join('files.v_nodes as n', static fn ($join) => $join
                        ->on('n.tenant_id', '=', 'j.company_id')
                        ->on('n.id', '=', 'j.output_node_id'))
                    ->join('files.doc_legal_holds as h', static fn ($join) => $join
                        ->on('h.company_id', '=', 'j.company_id')
                        ->on('h.target_id', '=', 'j.output_revision_id'))
                    ->where('j.company_id', $scope->scopeId)
                    ->where('j.id', $artifactId)
                    ->where('j.status', 'completed')
                    ->whereNull('n.trashed_at')
                    ->where('h.target_type', 'file_revision')
                    ->whereNull('h.released_at')
                    ->where('h.case_reference', 'like', self::SEAL_PREFIX.'%')
                    ->whereNotNull('j.output_revision_id')
                    ->whereNotNull('j.output_sha256')
                    ->first([
                        'j.id as artifact_id',
                        'j.output_node_id as node_id',
                        'n.kind as revision_kind',
                        'j.output_revision_id as revision_ref',
                        'j.output_sha256 as source_digest',
                        'j.finished_at as issued_at',
                        'h.id as hold_id',
                    ]);
                if ($row === null || !in_array($row->revision_kind, ['file', 'document'], true)) {
                    return null;
                }

                return [
                    'artifactId' => (string) $row->artifact_id,
                    'nodeId' => (string) $row->node_id,
                    'revisionKind' => $row->revision_kind,
                    'revisionRef' => (string) $row->revision_ref,
                    'sourceDigest' => strtolower((string) $row->source_digest),
                    'issuedAt' => (string) $row->issued_at,
                    'hold' => $row->hold_id !== null,
                    'state' => 'sealed',
                ];
            },
        );
    }

    /**
     * @return array{nodeId: string, revisionKind: 'file'|'document', revisionRef: string, digest: string, state: 'sealed'}
     */
    private static function sealedPayload(Connection $db, ScopeContext $scope, object $job): array
    {
        $kind = $db->table('files.v_nodes')
            ->where('tenant_id', $scope->scopeId)
            ->where('id', $job->output_node_id)
            ->whereNull('trashed_at')
            ->value('kind');
        if (!in_array($kind, ['file', 'document'], true)) {
            throw DocumentTemplatesProblems::fromCode('render_output_not_found', 404);
        }

        return [
            'nodeId' => (string) $job->output_node_id,
            'revisionKind' => $kind,
            'revisionRef' => (string) $job->output_revision_id,
            'digest' => strtolower((string) $job->output_sha256),
            'state' => 'sealed',
        ];
    }
}
