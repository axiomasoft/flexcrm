<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Repositories;

use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\DocumentVault\Application\Dtos\CreateSceneInput;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\CanvasDocumentCodec;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\CanvasDocumentType;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Drive\Contracts\DriveHandle;
use Vaulter\Drive\Http\Support\HttpOperationContextFactory;

final readonly class CreateSceneRepository
{
    public function __construct(
        private HttpOperationContextFactory $contexts,
        private DocumentsManager $documents,
        private ReadDrivePageRepository $pages,
    ) {}

    /**
     * Atomically creates a Vaulter node, flexcrm/canvas document, and initial revision.
     *
     * @return array<string, mixed>
     */
    public function create(FilesDrivePrincipal $actor, CreateSceneInput $input, Request $request): array
    {
        $content = CanvasDocumentCodec::instantiateTemplate($input->templateId);

        return $this->contexts->withinDrive($request, $input->driveId, function (DriveHandle $handle) use ($input, $content): array {
            $node = $this->documents->in($handle)->create(
                name: $input->name,
                type: CanvasDocumentType::KEY,
                content: $content,
                parent: $input->parentId,
            );
            $snapshot = $this->documents->in($handle)->content($node->id);
            $abilities = $handle->nodes()->abilitiesMany([$node])[$node->id] ?? null;

            return [
                'id' => $node->id,
                'nodeId' => $node->id,
                'driveId' => $node->driveId,
                'parentId' => $node->parentId,
                'name' => $node->name,
                'type' => CanvasDocumentType::KEY,
                'schemaVersion' => $snapshot->schemaVersion,
                'revisionId' => $snapshot->revisionId,
                'stateVersion' => $snapshot->stateVersion,
                'etag' => $node->etag,
                'content' => $snapshot->content->toArray(),
                'abilities' => [
                    'view' => (bool) ($abilities?->view ?? true),
                    'edit' => (bool) ($abilities?->edit ?? true),
                ],
            ];
        });
    }

    /**
     * Reads a flexcrm/canvas scene (head or pinned revision) enforcing node & revision ACL.
     *
     * @return array<string, mixed>
     */
    public function read(FilesDrivePrincipal $actor, string $nodeId, ?string $revisionId, Request $request): array
    {
        $driveId = $this->pages->driveOf($actor, $nodeId);

        return $this->contexts->withinDrive($request, $driveId, function (DriveHandle $handle) use ($nodeId, $revisionId): array {
            $node = $handle->nodes()->find($nodeId);
            if ($node === null || $node->kind !== 'document') {
                throw new NotFoundHttpException();
            }
            $snapshot = $this->documents->in($handle)->content($nodeId, $revisionId);
            if ($snapshot->type !== CanvasDocumentType::KEY) {
                throw new NotFoundHttpException();
            }
            $abilities = $handle->nodes()->abilitiesMany([$node])[$node->id] ?? null;

            return [
                'id' => $node->id,
                'nodeId' => $node->id,
                'driveId' => $node->driveId,
                'parentId' => $node->parentId,
                'name' => $node->name,
                'type' => $snapshot->type,
                'schemaVersion' => $snapshot->schemaVersion,
                'mode' => $revisionId !== null ? 'pin' : 'head',
                'revisionId' => $snapshot->revisionId,
                'stateVersion' => $snapshot->stateVersion,
                'etag' => $node->etag,
                'content' => $snapshot->content->toArray(),
                'abilities' => [
                    'view' => (bool) ($abilities?->view ?? false),
                    'edit' => $revisionId === null && (bool) ($abilities?->edit ?? false),
                ],
            ];
        });
    }
}
