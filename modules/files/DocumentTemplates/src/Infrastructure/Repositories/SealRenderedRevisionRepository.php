<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Infrastructure\Repositories;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\SealRenderedRevisionInput;
use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\Repositories\PgRenderJobs;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use Vaulter\Drive\Access\OperationGuard;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Enums\Operations\OperationKind;
use Vaulter\Drive\Models\Drive;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\ValueObjects\Access\Actor;

final readonly class SealRenderedRevisionRepository
{
    private const string SEAL_PREFIX = 'signing_seal:';
    private const string SEAL_PREFIX_LIKE = 'signing\_seal:';

    public function __construct(
        private DatabaseManager $database,
        private OfficeFilesTransactionContext $transaction,
        private PgRenderJobs $jobs,
        private JcsCanonicalizer $jcs,
        private OperationGuard $access,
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
                    ->whereIn('target_type', ['file_revision', 'node'])
                    ->whereRaw("case_reference LIKE 'signing\\_seal:%:' || ? || ':%' ESCAPE '\\'", [$keyHash])
                    ->whereNull('released_at')
                    ->first(['target_type', 'target_id', 'case_reference']);
                if ($byKey !== null) {
                    $parts = explode(':', (string) $byKey->case_reference);
                    if (($parts[1] ?? null) !== strtolower($input->job) || ($parts[3] ?? null) !== $fingerprint) {
                        throw DocumentTemplatesProblems::fromCode('idempotency_conflict', 409);
                    }
                    $replayedJob = $this->jobs->findCompletedForSeal($db, $scope, $input->job, lock: false)
                        ?? throw DocumentTemplatesProblems::fromCode('render_job_not_found', 404);
                    $replayed = self::sealedPayload($db, $scope, $replayedJob);
                    [$expectedTargetType, $expectedTargetId] = self::holdTarget($replayed['revisionKind'], $replayed['nodeId'], $replayed['revisionRef']);
                    if ($byKey->target_type !== $expectedTargetType || strtolower((string) $byKey->target_id) !== strtolower($expectedTargetId)) {
                        throw DocumentTemplatesProblems::fromCode('idempotency_conflict', 409);
                    }

                    return $replayed;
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

                [$holdTargetType, $holdTargetId] = self::holdTarget($node->kind, (string) $node->id, (string) $revision->id);
                $existingHold = $db->table('files.doc_legal_holds')
                    ->where('company_id', $scope->scopeId)
                    ->where('target_type', $holdTargetType)
                    ->where('target_id', $holdTargetId)
                    ->whereRaw("case_reference LIKE 'signing\\_seal:' || ? || ':%' ESCAPE '\\'", [strtolower($input->job)])
                    ->whereNull('released_at')
                    ->exists();
                if (!$existingHold) {
                    $reportingYear = (int) gmdate('Y');
                    $db->table('files.doc_legal_holds')->insert([
                        'id' => (string) Str::uuid7(),
                        'company_id' => $scope->scopeId,
                        'drive_id' => $node->drive_id,
                        'target_type' => $holdTargetType,
                        'target_id' => $holdTargetId,
                        'basis_code' => $input->basisCode(),
                        'reporting_year' => $reportingYear,
                        'retention_years' => $input->retentionYears(),
                        'hold_until' => $input->holdUntil($reportingYear),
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
                [$holdTargetType, $holdTargetId] = self::holdTarget($node->kind, (string) $node->id, $revisionRef);
                $holdQuery = $db->table('files.doc_legal_holds')
                    ->where('company_id', $scope->scopeId)
                    ->where('target_type', $holdTargetType)
                    ->where('target_id', $holdTargetId)
                    ->whereNull('released_at');
                if ($node->kind === 'document') {
                    $holdQuery->whereRaw("case_reference LIKE 'signing\\_seal:' || ? || ':%' ESCAPE '\\'", [strtolower((string) $job->id)]);
                }
                $hasHold = $holdQuery->exists();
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
     * Deduplicates active legal holds and intersects Files node read authorization (Ability::View).
     *
     * @return array{
     *   items: list<array{artifactId: string, nodeId: string, revisionKind: 'file'|'document', revisionRef: string, sourceDigest: string, issuedAt: string, hold: bool, state: 'sealed'|'held'}>,
     *   nextCursorAfter: array{string, string}|null
     * }
     */
    #[\NoDiscard]
    public function listSafeCandidates(
        ScopeContext $scope,
        Authorizable $actor,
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
            function (Connection $db) use ($scope, $actor, $state, $from, $until, $afterIssuedAt, $afterId, $bounded): array {
                $query = $db->table('files.doc_render_jobs as j')
                    ->join('files.v_nodes as n', static fn ($join) => $join
                        ->on('n.tenant_id', '=', 'j.company_id')
                        ->on('n.id', '=', 'j.output_node_id'))
                    ->where('j.company_id', $scope->scopeId)
                    ->where('j.status', 'completed')
                    ->whereNull('n.trashed_at')
                    ->whereIn('n.kind', ['file', 'document'])
                    ->whereNotNull('j.output_revision_id')
                    ->whereNotNull('j.output_sha256')
                    ->whereExists(static function ($sub) use ($scope): void {
                        $sub->selectRaw('1')
                            ->from('files.doc_legal_holds as h')
                            ->whereColumn('h.company_id', 'j.company_id')
                            ->where('h.company_id', $scope->scopeId)
                            ->whereNull('h.released_at')
                            ->whereRaw("h.case_reference LIKE '".self::SEAL_PREFIX_LIKE."' || lower(j.id::text) || ':%' ESCAPE '\\'")
                            ->where(static function ($target): void {
                                $target->where(static function ($file): void {
                                    $file->where('n.kind', 'file')
                                        ->where('h.target_type', 'file_revision')
                                        ->whereColumn('h.target_id', 'j.output_revision_id');
                                })->orWhere(static function ($doc): void {
                                    $doc->where('n.kind', 'document')
                                        ->where('h.target_type', 'node')
                                        ->whereColumn('h.target_id', 'j.output_node_id');
                                });
                            });
                    });

                if ($from !== null) {
                    $query->where('j.finished_at', '>=', $from);
                }
                if ($until !== null) {
                    $query->where('j.finished_at', '<=', $until);
                }
                if ($afterIssuedAt !== null && $afterId !== null) {
                    $query->whereRaw('(j.finished_at, j.id) < (?::timestamptz, ?::uuid)', [$afterIssuedAt, $afterId]);
                }

                $rows = $query
                    ->select([
                        'j.id as artifact_id',
                        'j.output_node_id as node_id',
                        'n.drive_id as drive_id',
                        'n.kind as revision_kind',
                        'j.output_revision_id as revision_ref',
                        'j.output_sha256 as source_digest',
                        'j.finished_at as issued_at',
                    ])
                    ->orderByDesc('j.finished_at')
                    ->orderByDesc('j.id')
                    ->limit($bounded + 1)
                    ->get();

                $hasMore = $rows->count() > $bounded;
                $slice = $hasMore ? $rows->slice(0, $bounded) : $rows;
                $lastRow = $slice->last();

                $items = [];
                foreach ($slice as $row) {
                    if (!$this->canViewNode($db, $scope, $actor, (string) $row->drive_id, (string) $row->node_id, (string) $row->artifact_id)) {
                        continue;
                    }
                    $items[] = [
                        'artifactId' => (string) $row->artifact_id,
                        'nodeId' => (string) $row->node_id,
                        'revisionKind' => $row->revision_kind,
                        'revisionRef' => (string) $row->revision_ref,
                        'sourceDigest' => strtolower((string) $row->source_digest),
                        'issuedAt' => (string) $row->issued_at,
                        'hold' => true,
                        'state' => $state === 'held' ? 'held' : 'sealed',
                    ];
                }

                return [
                    'items' => $items,
                    'nextCursorAfter' => $hasMore && $lastRow !== null
                        ? [(string) $lastRow->issued_at, (string) $lastRow->artifact_id]
                        : null,
                ];
            },
        );
    }

    /**
     * @return array{artifactId: string, nodeId: string, revisionKind: 'file'|'document', revisionRef: string, sourceDigest: string, issuedAt: string, hold: bool, state: 'sealed'}|null
     */
    #[\NoDiscard]
    public function findSafeArtifact(ScopeContext $scope, string $artifactId, Authorizable $actor): ?array
    {
        return $this->transaction->run(
            $this->database->connection('pgsql'),
            $scope,
            function (Connection $db) use ($scope, $artifactId, $actor): ?array {
                $row = $db->table('files.doc_render_jobs as j')
                    ->join('files.v_nodes as n', static fn ($join) => $join
                        ->on('n.tenant_id', '=', 'j.company_id')
                        ->on('n.id', '=', 'j.output_node_id'))
                    ->where('j.company_id', $scope->scopeId)
                    ->where('j.id', $artifactId)
                    ->where('j.status', 'completed')
                    ->whereNull('n.trashed_at')
                    ->whereIn('n.kind', ['file', 'document'])
                    ->whereNotNull('j.output_revision_id')
                    ->whereNotNull('j.output_sha256')
                    ->whereExists(static function ($sub) use ($scope): void {
                        $sub->selectRaw('1')
                            ->from('files.doc_legal_holds as h')
                            ->whereColumn('h.company_id', 'j.company_id')
                            ->where('h.company_id', $scope->scopeId)
                            ->whereNull('h.released_at')
                            ->whereRaw("h.case_reference LIKE '".self::SEAL_PREFIX_LIKE."' || lower(j.id::text) || ':%' ESCAPE '\\'")
                            ->where(static function ($target): void {
                                $target->where(static function ($file): void {
                                    $file->where('n.kind', 'file')
                                        ->where('h.target_type', 'file_revision')
                                        ->whereColumn('h.target_id', 'j.output_revision_id');
                                })->orWhere(static function ($doc): void {
                                    $doc->where('n.kind', 'document')
                                        ->where('h.target_type', 'node')
                                        ->whereColumn('h.target_id', 'j.output_node_id');
                                });
                            });
                    })
                    ->first([
                        'j.id as artifact_id',
                        'j.output_node_id as node_id',
                        'n.drive_id as drive_id',
                        'n.kind as revision_kind',
                        'j.output_revision_id as revision_ref',
                        'j.output_sha256 as source_digest',
                        'j.finished_at as issued_at',
                    ]);
                if ($row === null
                    || !$this->canViewNode($db, $scope, $actor, (string) $row->drive_id, (string) $row->node_id, (string) $row->artifact_id)) {
                    return null;
                }

                return [
                    'artifactId' => (string) $row->artifact_id,
                    'nodeId' => (string) $row->node_id,
                    'revisionKind' => $row->revision_kind,
                    'revisionRef' => (string) $row->revision_ref,
                    'sourceDigest' => strtolower((string) $row->source_digest),
                    'issuedAt' => (string) $row->issued_at,
                    'hold' => true,
                    'state' => 'sealed',
                ];
            },
        );
    }

    private function canViewNode(
        Connection $db,
        ScopeContext $scope,
        Authorizable $actor,
        string $driveId,
        string $nodeId,
        string $operationId,
    ): bool {
        if (!$actor instanceof Authenticatable
            || $scope->actorId === null
            || $scope->activeRoleId === null
            || (string) $actor->getAuthIdentifier() !== $scope->actorId) {
            return false;
        }
        $drive = Drive::on($db->getName())->useWritePdo()
            ->where('tenant_id', $scope->scopeId)
            ->where('status', 'active')
            ->whereKey($driveId)
            ->first();
        $node = Node::on($db->getName())->useWritePdo()
            ->where('tenant_id', $scope->scopeId)
            ->where('drive_id', $driveId)
            ->whereNull('trashed_at')
            ->whereKey($nodeId)
            ->first();
        if (!$drive instanceof Drive || !$node instanceof Node) {
            return false;
        }
        try {
            $this->access->authorize(
                DriveContext::for($drive, Actor::user($actor), $operationId),
                Ability::View,
                $node,
                OperationKind::Metadata,
            );

            return true;
        } catch (AuthorizationException) {
            return false;
        }
    }

    /** @return array{'file_revision'|'node', string} */
    private static function holdTarget(string $kind, string $nodeId, string $revisionId): array
    {
        return $kind === 'file' ? ['file_revision', $revisionId] : ['node', $nodeId];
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
