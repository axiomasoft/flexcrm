<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\Repositories;

use Closure;

use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\DocumentVault\Infrastructure\Wire\ReadProjectWriteScopeClient;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use FlexCrm\Modules\DocumentVault\Application\StorageGauge\Actions\ResolveStorageLimitAction;
use FlexCrm\Modules\DocumentVault\Contracts\TusPart;
use FlexCrm\Modules\DocumentVault\Contracts\TusPartRepository;
use FlexCrm\Modules\DocumentVault\Contracts\TusUploadOptions;
use FlexCrm\Modules\DocumentVault\Contracts\VaultScope;
use FlexCrm\Modules\DocumentVault\Domain\Upload\UploadRefusal;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories\PgStorageGaugeRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesScope;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Actions\Uploads\InitiateUploadAction;
use Vaulter\Drive\Data\Uploads\InitiateUploadInput;
use Vaulter\Drive\Enums\Uploads\UploadProtocol;
use Vaulter\Drive\Enums\Uploads\UploadStatus;
use Vaulter\Drive\Models\Drive;
use Vaulter\Drive\Models\Uploads\UploadSession;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Repositories\Uploads\UploadSessionStoreRepository;

final readonly class VaulterTusPartRepository implements TusPartRepository
{
    public function __construct(
        private InitiateUploadAction $initiate,
        private VaulterTusSessionReader $sessions,
        private ResolveStorageLimitAction $storageLimit,
        private PgStorageGaugeRepository $storageGauge,
        private ReadProjectWriteScopeClient $projects,
        private UploadSessionStoreRepository $sessionStore,
        private StateMachineSqlGuard $stateGuard,
        private VaulterDatabase $vaulter,
    ) {}

    public function start(VaultScope $scope, object $actor, string $drive, TusUploadOptions $input): string
    {
        if ($actor instanceof FilesDrivePrincipal && $input->node !== null && !$actor->mayUploadRevision($input->node)) {
            throw new AccessDeniedHttpException();
        }

        return $this->startSession($scope, $actor, $drive, $input)['upload'];
    }

    /** @param Closure(Connection): int $sequence */
    public function startRevision(VaultScope $scope, FilesDrivePrincipal $actor, string $drive, TusUploadOptions $input, string $key, string $etag, Closure $sequence): array
    {
        if ($input->node === null || !$actor->mayUploadRevision($input->node) || $input->sha256 === null) {
            throw new AccessDeniedHttpException();
        }

        return $this->startSession($scope, $actor, $drive, $input, $key, $etag, $sequence);
    }

    private function startSession(VaultScope $scope, object $actor, string $drive, TusUploadOptions $input, ?string $key = null, ?string $etag = null, ?Closure $sequence = null): array
    {
        if ($input->length > 5_368_709_120) {
            throw new UploadRefusal('upload_too_large', 413);
        }
        if ($input->length < 0) {
            throw new UploadRefusal('invalid_upload_session', 422);
        }
        $contextScope = FilesScope::context($scope);
        $limit = $this->storageLimit->execute($contextScope->accountId, $actor instanceof FilesDrivePrincipal ? $actor->versions['policy_epoch'] : 1);

        return $this->projects->startUpload($contextScope, $drive, $input->node ?? $input->parent, function (Connection $db) use ($contextScope, $actor, $drive, $input, $limit, $key, $etag, $sequence): array {
            $this->assertCurrent($db, $actor);
            $identity = VaulterTusSessionReader::actor($contextScope, $actor);
            $row = Drive::query()->whereKey($drive)->where('tenant_id', $contextScope->scopeId)->where('disk', 'vaulter_s3')->first();
            if ($row === null) {
                throw new NotFoundHttpException();
            }
            $metadata = ['files_tus_parts' => true];
            $expected = $input->expectedSequence;
            if ($key !== null) {
                $keyHash = hash('sha256', json_encode(['files.revision.upload', $contextScope->accountId, $contextScope->scopeId,
                    $contextScope->actorId, $contextScope->activeRoleId, $key], JSON_THROW_ON_ERROR));
                if (!$db->scalar('SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))', [$keyHash], false)) {
                    throw new UploadRefusal('upload_completion_in_progress', 409, retryable: true);
                }
                $matches = UploadSession::query()->where('tenant_id', $contextScope->scopeId)
                    ->whereRaw("metadata->>'f32_revision_key_hash' = ?", [$keyHash])->lock('for update nowait')->limit(2)->get();
                if ($matches->count() > 1) {
                    throw new UploadRefusal('idempotency_key_conflict', 409);
                }
                if (($existing = $matches->first()) !== null) {
                    $expected = $existing->metadata['expected_sequence'] ?? null;
                    if (!is_int($expected) || $existing->drive_id !== $drive || $existing->target_node_id !== $input->node
                        || !hash_equals((string) ($existing->metadata['f32_revision_fingerprint'] ?? ''), self::revisionFingerprint($input, $etag, $expected))) {
                        throw new UploadRefusal('idempotency_key_conflict', 409);
                    }
                    [$session] = $this->sessions->authorize($contextScope, $actor, $existing->upload_id, lock: true);
                    if ($session->status !== UploadStatus::Committed) {
                        $this->requireHostSession($session);
                        if (!$session->status->isOpen() && $session->status !== UploadStatus::Assembled) {
                            throw new UploadRefusal('upload_session_incomplete', 422);
                        }
                    }
                    $this->assertCurrent($db, $actor);

                    return ['upload' => $session->upload_id, 'offset' => $session->received_bytes, 'committed' => $session->status === UploadStatus::Committed];
                }
                $expected = $sequence($db);
                $metadata['f32_revision_key_hash'] = $keyHash;
                $metadata['f32_revision_fingerprint'] = self::revisionFingerprint($input, $etag, $expected);
            }
            $this->storageGauge->assertUploadFits($db, $contextScope->scopeId, $input->length, $limit);
            $context = DriveContext::for($row, $identity, (string) Str::uuid7());
            $initiateInput = new InitiateUploadInput(
                protocol: UploadProtocol::Tus,
                targetParent: $input->parent,
                targetName: $input->name,
                targetNode: $input->node,
                expectedSha256: $input->sha256,
                totalSizeBytes: $input->length,
                mimeType: $input->mime,
                metadata: $metadata,
                expectedSequence: $expected,
            );
            $upload = $this->initiate->execute($context, $initiateInput)->upload_id;
            $this->assertCurrent($db, $actor);

            return ['upload' => $upload, 'offset' => 0, 'committed' => false];
        });
    }

    private static function revisionFingerprint(TusUploadOptions $input, string $etag, int $sequence): string
    {
        return hash('sha256', json_encode([$input->node, $etag, $sequence, $input->length, $input->sha256, $input->name, $input->mime], JSON_THROW_ON_ERROR));
    }

    public function status(VaultScope $scope, object $actor, string $upload): array
    {
        $contextScope = FilesScope::context($scope);

        return $this->forSession($contextScope, $actor, $upload, function (Connection $db) use ($contextScope, $actor, $upload): array {
            [$session] = $this->sessions->authorize($contextScope, $actor, $upload);
            $this->requireHostSession($session);

            return ['offset' => $session->received_bytes, 'length' => $session->total_size_bytes];
        });
    }

    public function reserve(VaultScope $scope, object $actor, string $upload, int $offset, int $size, string $sha256): TusPart
    {
        $contextScope = FilesScope::context($scope);

        return $this->forSession($contextScope, $actor, $upload, function (Connection $db) use ($contextScope, $actor, $upload, $offset, $size, $sha256): TusPart {
            [$session] = $this->sessions->authorize($contextScope, $actor, $upload, lock: true);
            $this->requireHostSession($session);
            if (!$session->status->isOpen() || $size < 1 || $size > TusPart::MAX_BYTES
                || $offset < 0 || $offset > $session->total_size_bytes - $size) {
                throw new UploadRefusal('upload_chunk_mismatch', 422);
            }
            $parts = self::parts($db, $session);
            $row = (clone $parts)->where('byte_offset', $offset)->first();
            if ($row !== null) {
                if ((int) $row->size_bytes !== $size || !hash_equals($row->part_sha256, $sha256)) {
                    throw new UploadRefusal('upload_offset_conflict', 409);
                }

                return self::part($session, $row);
            }
            if ($offset !== $session->received_bytes || $parts->whereNull('received_at')->exists()) {
                throw new UploadRefusal('upload_offset_conflict', 409);
            }
            $number = (int) self::parts($db, $session)->max('part_no') + 1;
            // Small chunks are allowed, with a bound on total staged objects per session.
            if ($number > 10_000) {
                throw new UploadRefusal('upload_part_limit', 422);
            }
            $db->table('files.v_upload_parts')->insert([
                'upload_session_id' => $session->id,
                'tenant_id' => $session->tenant_id,
                'part_no' => $number,
                'byte_offset' => $offset,
                'size_bytes' => $size,
                'part_sha256' => $sha256,
            ]);

            return new TusPart((string) $contextScope->scopeId, $upload, $number, $offset, $size, $sha256);
        });
    }

    public function acknowledge(VaultScope $scope, object $actor, TusPart $part): int
    {
        $contextScope = FilesScope::context($scope);

        return $this->forSession($contextScope, $actor, $part->upload, function (Connection $db) use ($contextScope, $actor, $part): int {
            [$session] = $this->sessions->authorize($contextScope, $actor, $part->upload, lock: true);
            $this->requireHostSession($session);
            $query = self::parts($db, $session)->where('part_no', $part->number);
            $row = (clone $query)->first();
            if ($row === null || self::part($session, $row) != $part) {
                throw new UploadRefusal('upload_part_fence_lost', 409);
            }
            if ($row->received_at !== null && $session->received_bytes >= $part->endOffset()) {
                return $session->received_bytes;
            }
            if (!$session->status->isOpen() || $session->received_bytes !== $part->offset) {
                throw new UploadRefusal('upload_offset_conflict', 409);
            }
            if ($session->getTable() !== 'v_upload_sessions' || $session->getConnection() !== $db || $this->vaulter->connection() !== $db
                || ($session->status !== UploadStatus::Uploading && !$session->status->canTransitionTo(UploadStatus::Uploading))) {
                throw new UploadRefusal('upload_part_fence_lost', 409);
            }
            $query->update(['received_at' => now()]);
            $this->stateGuard->runGuarded('vaulter.upload.receive', ['files.v_upload_sessions'],
                fn () => $this->vaulter->write(fn () => $this->sessionStore->advanceReceived($session, $part->endOffset())), $db);

            return $part->endOffset();
        });
    }

    public static function parts(Connection $db, UploadSession $session): Builder
    {
        return $db->table('files.v_upload_parts')->where('upload_session_id', $session->id)->where('tenant_id', $session->tenant_id);
    }

    public static function part(UploadSession $session, object $row): TusPart
    {
        return new TusPart((string) $session->tenant_id, $session->upload_id, (int) $row->part_no, (int) $row->byte_offset, (int) $row->size_bytes, $row->part_sha256);
    }

    private function requireHostSession(UploadSession $session): void
    {
        VaulterTusSessionReader::requireUnexpired($session);
        if (($session->metadata['files_tus_parts'] ?? null) !== true || $session->total_size_bytes === null) {
            throw new NotFoundHttpException();
        }
    }

    private function forSession(ScopeContext $scope, object $actor, string $upload, callable $work): mixed
    {
        return $this->projects->upload($scope, $upload, function (Connection $db) use ($actor, $work) {
            $this->assertCurrent($db, $actor);
            $result = $work($db);
            $this->assertCurrent($db, $actor);

            return $result;
        });
    }

    private function assertCurrent(Connection $db, object $actor): void
    {
        if ($actor instanceof FilesDrivePrincipal) {
            if (!$actor->can(FilesDrivePrincipal::WRITE) || $actor->seatPoolEpoch === null) {
                throw new AccessDeniedHttpException();
            }
            $actor->assertCurrent($db);
        }
    }
}
