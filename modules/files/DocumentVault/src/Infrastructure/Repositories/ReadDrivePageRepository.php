<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Repositories;

use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\DocumentVault\Application\Dtos\ReadDrivePageInput;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories\PgAccessibleNodeRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\WorkspacePageCursor;
use FlexCrm\Modules\DocumentVault\Infrastructure\Wire\ReadProjectWriteScopeClient;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Vaulter\Drive\Access\OperationGuard;
use Vaulter\Drive\Data\Snapshots\Mapping\NodeSnapshotMapper;
use Vaulter\Drive\Http\Resources\Drive\NodeResource;
use Vaulter\Drive\Models\Drive;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Operations\DriveContext;
use Illuminate\Support\Str;
use Vaulter\ValueObjects\Access\Actor;

final readonly class ReadDrivePageRepository
{
    public function __construct(
        private DatabaseManager $database,
        private OfficeFilesTransactionContext $transaction,
        private PgAccessibleNodeRepository $nodes,
        private OperationGuard $access,
        private NodeSnapshotMapper $mapper,
        private WorkspacePageCursor $cursors,
        private ReadProjectWriteScopeClient $projects,
    ) {}

    public function read(FilesDrivePrincipal $actor, ReadDrivePageInput $input, Request $request, string $collection = 'drive-page'): array
    {
        return $this->projects->read($actor->scope, $input->driveId, function (Connection $db) use ($actor, $input, $request, $collection): array {
            $actor->assertCurrent($db);
            $selection = (array) $input;
            unset($selection['cursor']);
            $selection['collection'] = $collection;
            $context = $this->cursors->nodesContext($db, $actor, $selection, $input->driveId);
            $after = $this->cursors->open($input->cursor, $context);
            $nodes = $this->nodes->candidates($db, $actor, $input->driveId);
            $root = $db->table('files.v_drives')->where('tenant_id', $actor->scope->scopeId)->where('id', $input->driveId)->value('root_node_id');
            $parent = $input->parentId ?? $root;
            $breadcrumbs = $this->breadcrumbs($db, $actor, $nodes, $input->driveId, $root, $parent);
            $query = clone $nodes;
            if ($input->starred) {
                $ref = Actor::user($actor)->ref();
                $query->join('files.v_node_user_states as s', static fn ($join) => $join
                    ->on('s.tenant_id', 'n.tenant_id')->on('s.node_id', 'n.id')
                    ->where('s.actor_type', $ref->type)->where('s.actor_id', $ref->id)->whereNotNull('s.starred_at'));
            } elseif ($input->q !== null && trim($input->q) !== '') {
                if ($parent !== $root) {
                    $tree = $db->table('files.v_node_ancestors as a')->select('a.descendant_id')
                        ->where('a.tenant_id', $actor->scope->scopeId)->where('a.drive_id', $input->driveId)
                        ->where('a.ancestor_id', $parent);
                    $query->whereRaw('n.id = ANY (ARRAY('.$tree->toSql().'))', $tree->getBindings());
                }
            } else {
                $query->where('n.parent_id', $parent);
            }
            $query->where('n.id', '<>', $root);
            $this->published($query);
            if ($input->kind !== null) {
                $query->where('n.kind', $input->kind);
            }
            if ($input->q !== null && trim($input->q) !== '') {
                $query->whereRaw("n.name ILIKE ? ESCAPE '!'", ['%'.strtr(trim($input->q), ['!' => '!!', '%' => '!%', '_' => '!_']).'%']);
            }
            $total = (clone $query)->count('n.id');
            $order = match ($input->sort) {
                'modified' => 'COALESCE(n.content_modified_at, n.updated_at)',
                'starred' => 's.starred_at',
                default => $collection === 'drive-page' ? 'n.name_key' : 'n.name',
            };
            $direction = $input->sort === 'name' ? 'asc' : 'desc';
            if ($after !== null) {
                $position = json_decode($after, true, flags: JSON_THROW_ON_ERROR);
                if (!is_array($position) || count($position) !== 2 || !is_string($position[0]) || !is_string($position[1]) || !ReadDrivePageInput::uuid($position[1])) {
                    throw new UnprocessableEntityHttpException();
                }
                $operator = $direction === 'desc' ? '<' : '>';
                $query->whereRaw("($order, n.id) $operator (?, ?)", $position);
            }
            $rows = $query->select('n.id')->selectRaw("$order as position")->orderByRaw("$order $direction")
                ->orderBy('n.id', $direction)->limit($input->limit + 1)->get()->all();
            $hasNext = count($rows) > $input->limit;
            $rows = array_slice($rows, 0, $input->limit);
            $items = $this->resources($db, $actor, array_column($rows, 'id'), $request);
            if (count($items) !== count($rows) || $context !== $this->cursors->nodesContext($db, $actor, $selection, $input->driveId)) {
                throw new AccessDeniedHttpException();
            }
            $last = end($rows);
            $next = $hasNext ? $this->cursors->seal(json_encode([$last->position, $last->id], JSON_THROW_ON_ERROR), $context) : null;

            $actor->assertCurrent($db);

            return ['breadcrumbs' => $breadcrumbs, 'items' => $items, 'nextCursor' => $next, 'total' => $total];
        });
    }

    public function run(FilesDrivePrincipal $actor, callable $work): mixed
    {
        return $this->transaction->run($this->database->connection('pgsql'), $actor->scope, function (Connection $db) use ($actor, $work) {
            $actor->assertCurrent($db);
            $result = $work($db);
            $actor->assertCurrent($db);

            return $result;
        });
    }

    public function driveOf(FilesDrivePrincipal $actor, string $node): string
    {
        return $this->run($actor, function (Connection $db) use ($actor, $node): string {
            $drive = $db->table('files.v_nodes')->where('tenant_id', $actor->scope->scopeId)
                ->where('id', $node)->whereNull('trashed_at')->value('drive_id');

            return is_string($drive) ? $drive : throw new NotFoundHttpException();
        });
    }

    public function runForDrive(FilesDrivePrincipal $actor, string $drive, callable $work): mixed
    {
        return $this->projects->read($actor->scope, $drive, function (Connection $db) use ($actor, $work) {
            $actor->assertCurrent($db);
            $result = $work($db);
            $actor->assertCurrent($db);

            return $result;
        }, previewCreate: $actor->mayProjectCreate());
    }

    public function candidates(Connection $db, FilesDrivePrincipal $actor, string $drive): Builder
    {
        return $this->nodes->candidates($db, $actor, $drive);
    }

    public function published(Builder $query): void
    {
        $query->where(static fn (Builder $q) => $q->where('n.kind', '<>', 'file')->orWhereExists(
            static fn (Builder $files) => $files->selectRaw('1')->from('files.v_files as f')
                ->whereColumn('f.tenant_id', 'n.tenant_id')->whereColumn('f.node_id', 'n.id')->whereNotNull('f.current_revision_id')));
    }

    public function resources(Connection $db, FilesDrivePrincipal $actor, array $ids, Request $request): array
    {
        $nodes = Node::on($db->getName())->useWritePdo()->where('tenant_id', $actor->scope->scopeId)
            ->whereNull('trashed_at')->whereIn('id', $ids)->get()->keyBy('id');
        $groups = $nodes->groupBy('drive_id');
        $drives = Drive::on($db->getName())->useWritePdo()->where('tenant_id', $actor->scope->scopeId)
            ->where('status', 'active')->whereIn('id', $groups->keys()->all())->get()->keyBy('id');
        $identity = Actor::user($actor);
        $abilities = [];
        foreach ($groups as $driveId => $group) {
            if (($storage = $drives->get($driveId)) === null) {
                continue;
            }
            $context = DriveContext::for($storage, $identity, (string) Str::uuid7());
            $abilities += $this->access->abilitiesMany($context, $group->values());
        }
        $visible = [];
        foreach ($ids as $id) {
            if (isset($abilities[$id], $nodes[$id])) {
                $visible[] = $nodes[$id];
            }
        }
        $mapped = $this->mapper->mapMany($visible, $identity->ref());

        return array_map(static fn ($snapshot) => (new NodeResource($snapshot, $abilities[$snapshot->id]))->toArray($request), $mapped);
    }

    private function breadcrumbs(Connection $db, FilesDrivePrincipal $actor, Builder $nodes, string $drive, string $root, string $parent): array
    {
        $path = $db->table('files.v_node_ancestors as a')->where('a.tenant_id', $actor->scope->scopeId)
            ->where('a.drive_id', $drive)->where('a.descendant_id', $parent)->orderByDesc('a.depth')->pluck('a.ancestor_id')->all();
        if ($path === [] || $path[0] !== $root || end($path) !== $parent) {
            throw new NotFoundHttpException();
        }
        $names = (clone $nodes)->where('n.kind', 'folder')->whereIn('n.id', $path)->pluck('n.name', 'n.id');
        if (count($names) !== count($path)) {
            throw new NotFoundHttpException();
        }

        return array_map(static fn (string $id) => ['id' => $id, 'name' => $names[$id]], $path);
    }
}
