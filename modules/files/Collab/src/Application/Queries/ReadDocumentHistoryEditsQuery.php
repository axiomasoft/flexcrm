<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Queries;

use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\Collab\Application\Dtos\CollabPayloadOutput;
use FlexCrm\Modules\Collab\Application\Dtos\ReadDocumentHistoryEditsInput;
use FlexCrm\Modules\Collab\Infrastructure\Vaulter\DocumentEditHistory;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use FlexCrm\Modules\DocumentVault\Infrastructure\Repositories\ReadDrivePageRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Repositories\ReadNodeInspectorRepository;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromQuery;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

#[Operation(id: 'files.docs.history_edits', transactional: false, summary: 'Read verified block-level edit evidence across a revision pair')]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/docs/{id}/history-edits')]
#[RequiresPermission('files.objects.read')]
#[RequiresEntitlement(featureKey: 'files.collab.enabled')]
final readonly class ReadDocumentHistoryEditsQuery
{
    public function __construct(
        private ReadDrivePageRepository $pages,
        private ReadNodeInspectorRepository $inspector,
        private Request $request,
    ) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] #[FromQuery] ReadDocumentHistoryEditsInput $input, OperationContext $context): CollabPayloadOutput
    {
        [$scope, $actor] = RequireFilesScope::resolve($this->request);
        if (!$actor instanceof FilesDrivePrincipal || $actor->scope !== $scope || !$actor->can(FilesDrivePrincipal::READ)) {
            throw new AccessDeniedHttpException();
        }
        $input->validateRequest($this->request);
        $drive = $this->pages->driveOf($actor, $input->id);

        $payload = $this->pages->runForDrive($actor, $drive, function (Connection $db) use ($actor, $drive, $input): array {
            [$node] = $this->inspector->visible($db, $actor, $drive, [$input->id], $this->request);
            if ($node['kind'] !== 'document') {
                throw new NotFoundHttpException();
            }
            $lookup = static fn (string $revId) => $db->table('files.v_document_revisions as r')
                ->join('files.v_documents as d', static fn ($join) => $join
                    ->on('d.tenant_id', 'r.tenant_id')->on('d.id', 'r.document_id'))
                ->where('d.tenant_id', $actor->scope->scopeId)
                ->where('d.node_id', $input->id)
                ->where('d.type', 'vaulter/rich-text')
                ->where('r.id', $revId)
                ->where('r.status', 'committed')
                ->first(['r.id', 'r.number', 'r.collab_epoch']);

            $toRow = $lookup($input->toRevisionId) ?? throw new NotFoundHttpException();
            $to = ['id' => (string) $toRow->id, 'number' => (int) $toRow->number, 'collab_epoch' => (int) $toRow->collab_epoch];
            $from = null;
            if ($input->fromRevisionId !== null) {
                $fromRow = $lookup($input->fromRevisionId) ?? throw new NotFoundHttpException();
                $from = ['id' => (string) $fromRow->id, 'number' => (int) $fromRow->number, 'collab_epoch' => (int) $fromRow->collab_epoch];
            }

            return DocumentEditHistory::readRange($db, $actor->scope->scopeId, $input->id, $from, $to);
        });

        return new CollabPayloadOutput(
            payload: $payload,
            headers: ['Cache-Control' => 'private, no-store'],
        );
    }
}
