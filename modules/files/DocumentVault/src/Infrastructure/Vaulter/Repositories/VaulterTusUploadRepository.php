<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\Repositories;

use Closure;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentVault\Contracts\StagedUpload;
use FlexCrm\Modules\DocumentVault\Contracts\TusSession;
use FlexCrm\Modules\DocumentVault\Contracts\TusUploadRepository;
use FlexCrm\Modules\DocumentVault\Contracts\VaultScope;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Modules\DocumentVault\Domain\Upload\UploadRefusal;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesScope;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\VaulterStagedUpload;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\VaulterTusSession;
use FlexCrm\Modules\DocumentVault\Infrastructure\Wire\ReadProjectWriteScopeClient;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use LogicException;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Access\OperationGuard;
use Vaulter\Drive\Actions\Files\IngestFileAction;
use Vaulter\Drive\Data\Files\IngestFileInput;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Enums\Uploads\UploadStatus;
use Vaulter\Drive\Models\Uploads\UploadSession;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Operations\NodeLocator;
use Vaulter\Drive\Repositories\Uploads\UploadSessionStoreRepository;

final readonly class VaulterTusUploadRepository implements TusUploadRepository
{
    public function __construct(
        private ReadProjectWriteScopeClient $projects,
        private TusIdempotencyRegistry $idempotencyRegistry,
        private IngestFileAction $ingest,
        private VaulterTusSessionReader $sessionReader,
        private UploadSessionStoreRepository $sessions,
        private VaulterDatabase $vaulter,
        private NodeLocator $nodes,
        private OperationGuard $access,
        private VaulterUploadScanRepository $scans,
        private StateMachineSqlGuard $stateGuard,
    ) {}

    public function prepare(VaultScope $scope, object $actor, string $upload, string $key): TusSession|array
    {
        $contextScope = FilesScope::context($scope);

        return $this->withUpload($contextScope, $upload, function (Connection $db) use ($contextScope, $actor, $upload, $key): TusSession|array {
            $receipt = $this->idempotencyRegistry->find($db, $contextScope, $upload, $key);
            [$session, $context] = $this->sessionReader->authorize($contextScope, $actor, $upload, false);
            if ($receipt !== null) {
                $this->authorizeReplay($session, $context, $receipt);

                return $receipt;
            }
            $this->requireOpen($session);
            if (($session->metadata['files_tus_parts'] ?? null) === true) {
                $parts = VaulterTusPartRepository::parts($db, $session)->whereNotNull('received_at')->orderBy('part_no')->get();
                $session->setRelation('filesUploadParts', $parts->map(static fn (object $row) => VaulterTusPartRepository::part($session, $row))->all());
            }

            return new VaulterTusSession($session);
        });
    }

    public function complete(VaultScope $scope, object $actor, string $upload, string $key, StagedUpload $prepared): array
    {
        if (!$prepared instanceof VaulterStagedUpload) {
            throw new LogicException('Vault upload completion requires a Vaulter staged upload.');
        }
        $contextScope = FilesScope::context($scope);
        $vaulterPrepared = $prepared->prepared;

        return $this->withUpload($contextScope, $upload, function (Connection $db) use ($contextScope, $actor, $upload, $key, $vaulterPrepared): array {
            $this->idempotencyRegistry->lock($db, $contextScope, $key);
            [$session, $context] = $this->sessionReader->authorize($contextScope, $actor, $upload, true);
            $receipt = $this->idempotencyRegistry->find($db, $contextScope, $upload, $key);
            if ($receipt !== null) {
                $this->authorizeReplay($session, $context, $receipt);

                return $receipt;
            }
            $this->requireOpen($session);
            $facts = $vaulterPrepared->facts;
            if ($facts->size !== $session->total_size_bytes || $facts->size !== $session->received_bytes
                || ($session->expected_sha256 !== null && !hash_equals(strtolower($session->expected_sha256), $facts->sha256))) {
                throw new UploadRefusal('upload_content_mismatch', 422);
            }
            $target = $session->target_node_id === null ? null : $this->nodes->find($context, $session->target_node_id);
            $parent = $target !== null ? null : $this->nodes->find($context, $session->target_parent_id ?? $context->drive->root_node_id);
            $expected = ($session->metadata ?? [])['expected_sequence'] ?? null;
            if ($expected !== null && (!is_int($expected) || $expected < 0)) {
                throw new UploadRefusal('invalid_upload_sequence', 422);
            }

            return $this->vaulter->write(function () use ($db, $contextScope, $upload, $key, $session, $context, $vaulterPrepared, $facts, $target, $parent, $expected): array {
                if ($session->getTable() !== 'v_upload_sessions' || $session->getConnection() !== $db) {
                    throw new LogicException('Vault upload session connection or table differs from the Files transaction.');
                }
                if ($session->status !== UploadStatus::Assembled) {
                    if (!$session->status->canTransitionTo(UploadStatus::Assembled)) {
                        throw new UploadRefusal('upload_session_incomplete', 422);
                    }
                    $this->stateGuard->runGuarded('vaulter.upload.assemble', ['files.v_upload_sessions'],
                        fn () => $this->sessions->transition($session, UploadStatus::Assembled), $db);
                }
                $input = new IngestFileInput(
                    storage: $context->drive, stream: null, originalName: $facts->name, mimeType: $session->mime_type,
                    into: $parent, name: $session->target_name, targetNode: $target, expectedSequence: $expected,
                    prepared: $vaulterPrepared, declaredMimeType: $session->mime_type,
                );
                $tables = ['files.v_scan_obligations'];
                if ($target !== null) {
                    if ($target->getConnection() !== $db || $context->drive->getConnection() !== $db
                        || (string) $target->id !== (string) $session->target_node_id
                        || (string) $target->drive_id !== (string) $context->driveId() || (string) $target->tenant_id !== $contextScope->scopeId) {
                        throw new UploadRefusal('upload_receipt_conflict', 409);
                    }
                    $tables[] = 'files.v_file_revisions';
                }
                $result = $this->stateGuard->runGuarded('vaulter.scan.reuse', $tables,
                    fn () => $this->ingest->receipt($context, $input), $db);
                $this->scans->record($result->revision, $facts->sha256, $facts->size);
                $fingerprint = hash('sha256', json_encode([$upload, $facts->name, $facts->size, $facts->sha256], JSON_THROW_ON_ERROR));
                if (!$session->status->canTransitionTo(UploadStatus::Committed)) {
                    throw new UploadRefusal('upload_receipt_conflict', 409);
                }
                $this->stateGuard->runGuarded('vaulter.upload.commit', ['files.v_upload_sessions'],
                    fn () => $this->sessions->markCommitted($session, $result->revision->blob_id, $result->node->id, $result->revision->id, $fingerprint), $db);
                $receipt = ['node_id' => (string) $result->node->id, 'revision_id' => (string) $result->revision->id];
                $this->idempotencyRegistry->store($db, $contextScope, $upload, $key, $receipt);

                return $receipt;
            });
        });
    }

    private function withUpload(ScopeContext $scope, string $upload, Closure $work): mixed
    {
        $entered = false;
        try {
            return $this->projects->upload($scope, $upload, static function (Connection $db) use ($work, &$entered) {
                $entered = true;

                return $work($db);
            });
        } catch (QueryException $failure) {
            if ($entered || ($failure->errorInfo[0] ?? null) !== '55P03') {
                throw $failure;
            }
            throw DocumentVaultProblems::fromCode('upload_completion_in_progress', 409, retryable: true);
        } catch (UploadRefusal $failure) {
            throw DocumentVaultProblems::fromUploadRefusal($failure);
        }
    }

    /** @param array{node_id:string, revision_id:string} $receipt */
    private function authorizeReplay(UploadSession $session, DriveContext $context, array $receipt): void
    {
        $target = $session->target_node_id === null ? null : $this->nodes->find($context, $session->target_node_id);
        if ($target !== null) {
            $this->access->authorize($context, Ability::Edit, $target);
        } else {
            $parent = $this->nodes->find($context, $session->target_parent_id ?? $context->drive->root_node_id);
            $this->access->authorizeCreate($context, $parent);
        }
        if ($session->status !== UploadStatus::Committed || $receipt['node_id'] !== (string) $session->result_node_id
            || $receipt['revision_id'] !== (string) $session->result_revision_id) {
            throw new UploadRefusal('upload_receipt_conflict', 409);
        }
    }

    private function requireOpen(UploadSession $session): void
    {
        VaulterTusSessionReader::requireUnexpired($session);
        if ((!$session->status->isOpen() && $session->status !== UploadStatus::Assembled)
            || $session->total_size_bytes === null || $session->received_bytes !== $session->total_size_bytes) {
            throw new UploadRefusal('upload_session_incomplete', 422);
        }
    }
}
