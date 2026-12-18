<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Http;

use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\DocumentVault\Application\Upload\Actions\AppendTusPartAction;
use FlexCrm\Modules\DocumentVault\Application\Upload\Actions\CompleteTusUploadAction;
use FlexCrm\Modules\DocumentVault\Contracts\TusPart;
use FlexCrm\Modules\DocumentVault\Contracts\TusUploadOptions;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Modules\DocumentVault\Domain\Upload\UploadRefusal;
use FlexCrm\Modules\DocumentVault\Infrastructure\Repositories\ReadDrivePageRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Repositories\ReadNodeInspectorRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesScope;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\Repositories\VaulterTusPartRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\Repositories\VaulterTusSessionReader;
use FlexCrm\Modules\DocumentVault\Infrastructure\Wire\ReadProjectWriteScopeClient;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\FilesHttpBoundary;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Vaulter\Drive\Access\OperationGuard;
use Vaulter\Drive\Data\Snapshots\Mapping\FileRevisionSnapshotMapper;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Http\Resources\FileRevisionResource;
use Vaulter\Drive\Http\Resources\NodeResponses;
use Vaulter\Drive\Models\FileRevision;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Exceptions\Contracts\ProblemException;

/** Host encrypted upload for the existing Vaulter multipart revision route. */
final readonly class UploadVaultRevision
{
    public function __construct(
        private DatabaseManager $database,
        private ReadDrivePageRepository $pages,
        private ReadNodeInspectorRepository $inspector,
        private ReadProjectWriteScopeClient $projects,
        private VaulterTusPartRepository $sessions,
        private AppendTusPartAction $append,
        private CompleteTusUploadAction $complete,
        private NodeResponses $nodes,
        private OperationGuard $access,
        private FileRevisionSnapshotMapper $revisions,
    ) {}

    public function handle(Request $request, FilesDrivePrincipal $actor): Response
    {
        try {
            return $this->upload($request, $actor);
        } catch (UploadRefusal $failure) {
            return FilesHttpBoundary::project($request, DocumentVaultProblems::fromUploadRefusal($failure));
        } catch (ProblemException $failure) {
            return FilesHttpBoundary::project($request, DocumentVaultProblems::fromCode($failure->problemCode(), $failure->httpStatus()));
        } catch (QueryException $failure) {
            if (($failure->errorInfo[0] ?? null) !== '55P03') {
                throw $failure;
            }

            return FilesHttpBoundary::project($request, DocumentVaultProblems::fromCode('upload_completion_in_progress', 409, retryable: true));
        }
    }

    private function upload(Request $request, FilesDrivePrincipal $actor): Response
    {
        $node = $request->route('node');
        if (!is_string($node) || !$actor->mayUploadRevision($node)) {
            throw new NotFoundHttpException();
        }
        if ($this->database->connection('pgsql')->transactionLevel() !== 0) {
            throw new UploadRefusal('service_unavailable', 503, retryable: true);
        }
        $key = $request->headers->all('Idempotency-Key');
        $etag = $request->headers->all('If-Match');
        if (count($key) !== 1 || !preg_match('/\A[A-Za-z0-9._:-]{1,200}\z/', $key[0])) {
            throw new UploadRefusal('invalid_idempotency_key', 422);
        }
        if (count($etag) !== 1 || !preg_match('/\A"[\x21\x23-\x7e]{1,200}"\z/', $etag[0])) {
            throw new UploadRefusal('precondition_required', 428);
        }
        $file = $request->file('file');
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            throw new UploadRefusal('invalid_upload_session', 422);
        }
        $stream = $actor->revisionUploadStream($request);
        try {
            $stat = fstat($stream);
            if ($stat === false || $stat['size'] < 0 || $stat['size'] > 5_368_709_120) {
                throw new UploadRefusal('upload_too_large', 413);
            }
            $facts = $actor->revisionUploadFacts($request);
            if ($facts['size'] !== $stat['size'] || !rewind($stream)) {
                throw new UploadRefusal('upload_content_mismatch', 422);
            }
            $input = new TusUploadOptions($facts['size'], null, $node, $facts['original_name'], $facts['client_mime'], $facts['sha256']);
            $scope = new FilesScope($actor->scope);
            $drive = $this->pages->driveOf($actor, $node);
            $session = $this->sessions->startRevision($scope, $actor, $drive, $input, $key[0], $etag[0],
                fn (Connection $db): int => $this->nodes->expectedSequence($request, $this->inspector->handle($db, $actor, $drive), $node, Ability::Edit));
            if (!$session['committed']) {
                $this->appendRemaining($scope, $actor, $session['upload'], $stream, $session['offset'], $input->length);
            }
            $receipt = $this->complete->execute($scope, $actor, $session['upload'], 'f32-revision:'.hash('sha256', $key[0]));
            if ($receipt['node_id'] !== $node) {
                throw new NotFoundHttpException();
            }

            return $this->revisionResponse($actor, $drive, $node, $receipt['revision_id']);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /** @param resource $stream */
    private function appendRemaining(FilesScope $scope, FilesDrivePrincipal $actor, string $upload, mixed $stream, int $offset, int $length): void
    {
        if ($offset < 0 || $offset > $length || fseek($stream, $offset) !== 0) {
            throw new UploadRefusal('upload_offset_conflict', 409);
        }
        while ($offset < $length) {
            $part = fopen('php://memory', 'w+b');
            if ($part === false) {
                throw new UploadRefusal('service_unavailable', 503, retryable: true);
            }
            $size = min(TusPart::MAX_BYTES, $length - $offset);
            try {
                if (stream_copy_to_stream($stream, $part, $size) !== $size || !rewind($part)) {
                    throw new UploadRefusal('upload_content_mismatch', 422);
                }
                $next = $this->append->execute($scope, $actor, $upload, $offset, $part);
            } finally {
                fclose($part);
            }
            if ($next !== $offset + $size) {
                throw new UploadRefusal('upload_offset_conflict', 409);
            }
            $offset = $next;
        }
    }

    private function revisionResponse(FilesDrivePrincipal $actor, string $drive, string $nodeId, string $revisionId): Response
    {
        $revision = $this->projects->room($actor->scope, $drive, $nodeId, function (Connection $db) use ($actor, $drive, $nodeId, $revisionId) {
            $actor->assertCurrent($db);
            $node = Node::query()->whereKey($nodeId)->where('tenant_id', $actor->scope->scopeId)
                ->where('drive_id', $drive)->whereNull('trashed_at')->first() ?? throw new NotFoundHttpException();
            $storage = $node->storage()->first() ?? throw new NotFoundHttpException();
            $context = DriveContext::for($storage, VaulterTusSessionReader::actor($actor->scope, $actor), (string) Str::uuid7());
            $this->access->authorize($context, Ability::Edit, $node);
            $file = $node->file()->first() ?? throw new NotFoundHttpException();
            $revision = $file->versions()->whereKey($revisionId)->first();
            if (!$revision instanceof FileRevision) {
                throw new NotFoundHttpException();
            }
            $actor->assertCurrent($db);

            return $this->revisions->map($revision, $file);
        });
        $response = (new FileRevisionResource($revision))->response()->setStatusCode(201);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
