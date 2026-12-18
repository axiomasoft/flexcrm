<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Queries;

use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\DocumentVault\Application\Dtos\ReadDrivePageInput;
use FlexCrm\Modules\DocumentVault\Application\Dtos\RecentNodesInput;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use FlexCrm\Modules\DocumentVault\Infrastructure\Repositories\ReadDrivePageRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\WorkspacePageCursor;
use Illuminate\Database\Connection;
use FlexCrm\Modules\DocumentVault\Application\Dtos\RecentNodesOutput;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromQuery;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

#[Operation(id: 'files.nodes.recent', transactional: false, summary: 'List current visible recent nodes')]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/files/recent')]
#[RequiresPermission('files.objects.read')]
#[RequiresEntitlement(featureKey: 'files.vault.enabled')]
final readonly class ListRecentNodesQuery
{
    public function __construct(private ReadDrivePageRepository $pages, private WorkspacePageCursor $cursors, private Request $request) {}

    #[\NoDiscard]
    public function execute(#[FromQuery] RecentNodesInput $input, OperationContext $context): RecentNodesOutput
    {
        $request = $this->request;
        [$scope, $actor] = RequireFilesScope::resolve($request);
        if (!$actor instanceof FilesDrivePrincipal || $actor->scope !== $scope || !$actor->can(FilesDrivePrincipal::READ)) {
            throw new AccessDeniedHttpException();
        }
        $data = ReadDrivePageInput::query($request, ['driveId', 'cursor', 'limit']);
        $limit = ReadDrivePageInput::limit($data['limit'] ?? '50');
        $drive = $data['driveId'] ?? null;
        if ($input->driveId !== $drive || $input->limit !== $limit || $input->cursor !== ($data['cursor'] ?? null)) {
            throw new UnprocessableEntityHttpException();
        }
        if ($drive !== null && !ReadDrivePageInput::uuid($drive)) {
            throw new UnprocessableEntityHttpException();
        }
        [$marks, $context] = $this->pages->run($actor, function (Connection $db) use ($actor, $drive, $limit): array {
            $marks = $this->marks($db, $actor, $drive);
            $selection = ['collection' => 'recent', 'driveId' => $drive, 'limit' => $limit, 'marks' => $marks->all()];

            return [$marks, $this->cursors->nodesContext($db, $actor, $selection, $drive)];
        });
        $after = $this->cursors->open($data['cursor'] ?? null, $context);
        $byId = [];
        foreach ($marks->groupBy('drive_id') as $id => $group) {
            try {
                $resources = $this->pages->runForDrive($actor, $id, function (Connection $db) use ($actor, $id, $group, $request): array {
                    $candidates = $this->pages->candidates($db, $actor, $id)->whereIn('n.id', $group->pluck('node_id')->all());
                    $this->pages->published($candidates);

                    return $this->pages->resources($db, $actor, $candidates->pluck('n.id')->all(), $request);
                });
                $byId += array_column($resources, null, 'id');
            } catch (NotFoundHttpException|AccessDeniedHttpException) {
                // A recent mark cannot confer visibility.
            }
        }
        $fresh = $this->pages->run($actor, function (Connection $db) use ($actor, $drive, $limit): string {
            $selection = ['collection' => 'recent', 'driveId' => $drive, 'limit' => $limit, 'marks' => $this->marks($db, $actor, $drive)->all()];

            return $this->cursors->nodesContext($db, $actor, $selection, $drive);
        });
        if ($context !== $fresh) {
            throw new AccessDeniedHttpException();
        }
        $marks = $marks->filter(static fn ($mark) => isset($byId[$mark->node_id]))->values();
        if ($after !== null) {
            $index = $marks->search(static fn ($mark) => $mark->id === $after);
            if ($index === false) {
                throw new UnprocessableEntityHttpException();
            }
            $marks = $marks->slice($index + 1)->values();
        }
        $hasNext = $marks->count() > $limit;
        $marks = $marks->take($limit);
        $items = $marks->map(static fn ($mark) => $byId[$mark->node_id] + ['openedAt' => $mark->opened_at])->all();
        return new RecentNodesOutput($items, $hasNext ? $this->cursors->seal($marks->last()->id, $context) : null);
    }

    private function marks(Connection $db, FilesDrivePrincipal $actor, ?string $drive): \Illuminate\Support\Collection
    {
        $scope = $actor->scope;
        $query = $db->table('files.recent_nodes as r')->join('files.v_nodes as n', static fn ($join) => $join
            ->on('n.tenant_id', 'r.company_id')->on('n.id', 'r.node_id'))
            ->where('r.company_id', $scope->scopeId)->where('r.actor_id', $scope->actorId)->whereNull('n.trashed_at')
            ->whereRaw("r.opened_at > statement_timestamp() - interval '90 days'");
        if ($drive !== null) {
            $query->where('n.drive_id', $drive);
        }

        return $query->orderByDesc('r.opened_at')->orderByDesc('r.id')->limit(100)
            ->get(['r.id', 'r.node_id', 'r.opened_at', 'n.drive_id']);
    }

}
