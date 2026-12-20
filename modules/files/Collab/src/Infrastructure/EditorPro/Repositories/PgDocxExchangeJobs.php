<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Infrastructure\EditorPro\Repositories;

use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Modules\Collab\Domain\Exchange\DocxClaim;
use FlexCrm\Modules\Collab\Domain\Exchange\DocxExchangeJobs;
use FlexCrm\Modules\Collab\Domain\Exchange\DocxJob;
use FlexCrm\Modules\Collab\Domain\Exchange\DocxLimits;
use FlexCrm\Modules\Collab\Domain\Exchange\DocxSource;
use FlexCrm\Modules\Collab\Infrastructure\EditorPro\DocxQueue;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use LogicException;
use stdClass;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Drive\Access\OperationGuard;
use Vaulter\Drive\DriveHandle;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Enums\Operations\OperationKind;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\EditorPro\Contracts\ContentProtectionPolicy;

final readonly class PgDocxExchangeJobs implements DocxExchangeJobs
{
    private const string TABLE = 'files.v_document_exchange_jobs';

    public function __construct(
        private EditorDocumentSession $session,
        private DocumentsManager $documents,
        private OfficeFilesTransactionContext $transaction,
        private DatabaseManager $database,
        private DocxQueue $queue,
        private OperationGuard $access,
        private ?ContentProtectionPolicy $protection = null,
        private ?StateMachineSqlGuard $sqlGuard = null,
    ) {}

    public function source(ScopeContext $scope, Authorizable $actor, string $node, string $kind): DocxSource
    {
        return $this->authorized($scope, $actor, $node, $kind, function (Connection $db, DriveHandle $drive, Node $row) use ($kind): DocxSource {
            $head = $this->documents->in($drive)->content((string) $row->id);
            if ($head->type !== 'vaulter/rich-text' || ($kind === 'import' && !$head->editable)) {
                throw new UnprocessableEntityHttpException('DOCX exchange requires a compatible rich-text document.');
            }

            return new DocxSource((string) $row->drive_id, $head->epoch, $head->stateVersion,
                $kind === 'export' ? $head->content->toArray() : null);
        });
    }

    public function replay(ScopeContext $scope, Authorizable $actor, string $node, string $kind, string $key, string $digest): ?DocxJob
    {
        return $this->authorized($scope, $actor, $node, $kind, function (Connection $db, DriveHandle $drive, Node $row) use ($scope, $key, $digest): ?DocxJob {
            $document = $this->documents->in($drive)->metadata((string) $row->id)->documentId;
            $existing = $this->forActor($db, $scope, $document)->where('request_key', $key)->first();

            return $existing === null ? null : $this->matching($db, $existing, $digest);
        });
    }

    public function register(
        ScopeContext $scope, Authorizable $actor, string $node, string $job, string $kind, string $key,
        string $digest, string $blob, DocxSource $source,
    ): DocxJob {
        $envelope = $this->queue->prepare($scope, $job);

        return $this->authorized($scope, $actor, $node, $kind, function (Connection $db, DriveHandle $drive, Node $row) use (
            $scope, $job, $kind, $key, $digest, $blob, $source, $envelope
        ): DocxJob {
            $document = $this->documents->in($drive)->metadata((string) $row->id)->documentId;
            $identity = $this->identity($scope, $document) + ['request_key' => $key];
            $added = $db->affectingStatement(<<<'SQL'
                INSERT INTO files.v_document_exchange_jobs
                    (id, tenant_id, project_scope, effective_subject, document_id, request_key, request_fingerprint,
                     kind, format, profile_id, source_blob_id, source_generation, source_position)
                VALUES (?, ?, ?, ?, ?, ?, decode(?, 'hex'), ?, 'docx', ?, ?, ?, ?)
                ON CONFLICT (tenant_id, project_scope, effective_subject, document_id, request_key) DO NOTHING
                SQL, [$job, ...array_values($identity), $digest, $kind, DocxLimits::PROFILE, $blob, $source->generation, $source->position]);
            $entry = $db->table(self::TABLE)->where($identity)->first() ?? throw new LogicException('Missing DOCX intent.');
            if ($added === 1) {
                $this->pin($db, $scope, $blob, 'editor_pro.docx_source', $job);
                $this->queue->push($db, $envelope);
            }

            return $this->matching($db, $entry, $digest);
        });
    }

    public function status(ScopeContext $scope, Authorizable $actor, string $node, string $job): DocxJob
    {
        if (!Str::isUuid($job)) {
            throw new NotFoundHttpException();
        }
        return $this->session->run($scope, $actor, $node, Ability::View, OperationKind::Metadata, function (
            Connection $db, DriveHandle $drive, Node $row, DriveContext $context
        ) use ($scope, $job): DocxJob {
            $document = $this->documents->in($drive)->metadata((string) $row->id)->documentId;
            $entry = $this->forActor($db, $scope, $document)->where('id', $job)->first() ?? throw new NotFoundHttpException();
            if ($entry->kind === 'export') {
                $this->access->authorize($context, Ability::Download, $row, OperationKind::ContentEgress);
                $this->assertExportAllowed($context, (string) $row->id);
            } else {
                $this->access->authorize($context, Ability::Edit, $row, OperationKind::Mutation);
                if ($this->protection?->allowsWrite($context, (string) $row->id, 'exchange.import') === false) {
                    throw new AccessDeniedHttpException();
                }
            }

            return self::job($entry);
        });
    }

    public function claim(ScopeContext $scope, string $job): ?DocxClaim
    {
        $db = $this->database->connection('pgsql');
        if ($db->getDriverName() !== 'pgsql' || $db->getConfig('username') !== 'office_files_worker'
            || $db->transactionLevel() !== 0
            || $db->scalar("SELECT session_user = 'office_files_worker' AND current_user = session_user", [], false) !== true) {
            throw new LogicException('DOCX conversion requires an idle Files worker connection.');
        }

        return $this->transaction->run($db, $scope, function (Connection $db) use ($scope, $job): ?DocxClaim {
            $token = (string) Str::uuid7();
            $update = static fn () => $db->selectOne(<<<'SQL'
                WITH candidate AS (
                    SELECT id FROM files.v_document_exchange_jobs
                    WHERE id = ? AND tenant_id = ?
                        AND (state = 'queued' OR (state = 'running' AND lease_until <= clock_timestamp()))
                    FOR UPDATE SKIP LOCKED
                )
                UPDATE files.v_document_exchange_jobs j
                SET state = 'running', lease_token = ?, lease_until = clock_timestamp() + (? * interval '1 second'),
                    updated_at = clock_timestamp()
                FROM files.v_documents d JOIN files.v_nodes n ON n.id = d.node_id AND n.tenant_id = d.tenant_id
                WHERE j.id = (SELECT id FROM candidate) AND j.document_id = d.id AND j.tenant_id = d.tenant_id
                    AND n.trashed_at IS NULL
                RETURNING j.source_blob_id, j.kind, n.drive_id
                SQL, [$job, $scope->scopeId, $token, DocxQueue::LEASE], false);
            $claim = $this->sqlGuard !== null
                ? $this->sqlGuard->runGuarded('vaulter.document.docx_exchange', ['files.v_document_exchange_jobs'], $update, $db)
                : $update();

            return $claim === null ? null : new DocxClaim($job, $token, $claim->source_blob_id, $claim->drive_id, $claim->kind);
        });
    }

    public function finish(ScopeContext $scope, DocxClaim $claim, ?string $output, ?string $error): void
    {
        $this->transaction->run($this->database->connection('pgsql'), $scope, function (Connection $db) use ($scope, $claim, $output, $error): void {
            $query = $db->table(self::TABLE)->where('tenant_id', $scope->scopeId)->where('id', $claim->job)
                ->where('state', 'running')->where('lease_token', $claim->token)->whereRaw('lease_until > clock_timestamp()');
            if ($query->lockForUpdate()->first() === null) {
                throw new ConflictHttpException('The DOCX worker lease expired.');
            }
            if ($output !== null) {
                $this->pin($db, $scope, $output, 'editor_pro.docx_output', $claim->job);
            }
            $state = match (true) {
                $error !== null => 'failed',
                $claim->kind === 'import' => 'preview_ready',
                default => 'completed',
            };
            $write = static fn (): int => $query->update([
                'state' => $state,
                'output_blob_id' => $output,
                'error_code' => $error,
                'lease_token' => null,
                'lease_until' => null,
                'finished_at' => $db->raw('clock_timestamp()'),
                'updated_at' => $db->raw('clock_timestamp()'),
            ]);
            $updated = $this->sqlGuard !== null
                ? $this->sqlGuard->runGuarded('vaulter.document.docx_exchange', ['files.v_document_exchange_jobs'], $write, $db)
                : $write();
            if ($updated !== 1) {
                throw new ConflictHttpException('The DOCX worker lease expired.');
            }
        });
    }

    /**
     * @template T
     * @param callable(Connection, DriveHandle, Node): T $work
     * @return T
     */
    private function authorized(ScopeContext $scope, Authorizable $actor, string $node, string $kind, callable $work): mixed
    {
        $export = $kind === 'export';
        return $this->session->run($scope, $actor, $node, $export ? Ability::Download : Ability::Edit,
            $export ? OperationKind::ContentEgress : OperationKind::Mutation, function (Connection $db, DriveHandle $drive, Node $row, DriveContext $context) use ($export, $work): mixed {
                if ($export) {
                    $this->assertExportAllowed($context, (string) $row->id);
                } elseif ($this->protection?->allowsWrite($context, (string) $row->id, 'exchange.import') === false) {
                    throw new AccessDeniedHttpException();
                }
                return $work($db, $drive, $row);
            });
    }

    private function assertExportAllowed(DriveContext $context, string $node): void
    {
        if ($this->protection?->allowsExport($context, $node, 'docx') === false) {
            throw new AccessDeniedHttpException();
        }
    }

    private function pin(Connection $db, ScopeContext $scope, string $blob, string $owner, string $job): void
    {
        // The Vault GC takes this row lock before rechecking the absence of live references.
        if ($db->table('files.v_blobs')->where('tenant_id', $scope->scopeId)->where('id', $blob)
            ->where('status', 'committed')->lockForUpdate()->first(['id']) === null) {
            throw new ConflictHttpException('The DOCX artifact is no longer available.');
        }
        $db->table('files.v_blob_references')->insertOrIgnore([
            'id' => (string) Str::uuid7(),
            'tenant_id' => $scope->scopeId,
            'blob_id' => $blob,
            'owner_type' => $owner,
            'reference_key' => $job,
        ]);
    }

    private function forActor(Connection $db, ScopeContext $scope, string $document): Builder
    {
        return $db->table(self::TABLE)->where($this->identity($scope, $document));
    }

    /** @return array<string, string|null> */
    private function identity(ScopeContext $scope, string $document): array
    {
        return ['tenant_id' => $scope->scopeId, 'project_scope' => $scope->accountId,
            'effective_subject' => $scope->actorId, 'document_id' => $document];
    }

    private function matching(Connection $db, stdClass $entry, string $digest): DocxJob
    {
        $stored = $db->table(self::TABLE)->where('id', $entry->id)->selectRaw("encode(request_fingerprint, 'hex') AS digest")->first()?->digest;
        if (!is_string($stored) || !hash_equals($stored, $digest)) {
            throw new ConflictHttpException('The idempotency key already belongs to a different DOCX request.');
        }

        return self::job($entry);
    }

    private static function job(stdClass $entry): DocxJob
    {
        return new DocxJob($entry->id, $entry->kind, $entry->state, $entry->output_blob_id,
            $entry->error_code, (int) $entry->source_generation, (int) $entry->source_position);
    }
}
