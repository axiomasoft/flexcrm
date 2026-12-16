<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Workspace;

use FlexChassis\Kernel\Identifiers\UuidV7;
use Illuminate\Database\Eloquent\Builder;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Enums\DriveStatus;
use Vaulter\Drive\Enums\NodeKind;
use Vaulter\Drive\Models\Drive;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Repositories\NodeReadRepository;
use Vaulter\Drive\Support\NodeName;

/** Company ownership, fixed project folder IDs and the project filter supplied by the host. */
final readonly class CompanyDrive
{
    public const DISK = 'workspace_local';

    private function __construct(
        public Drive $drive,
        public string $user,
        private array $allowed,
        private NodeReadRepository $nodes,
    ) {}

    public static function open(string $tenant, string $user, array $projects): self
    {
        $owner = ['tenant_id' => $tenant, 'profile' => 'company', 'owner_type' => 'company', 'owner_id' => $tenant];
        $drive = Drive::query()->where($owner)->first();
        $created = false;
        if ($drive === null) {
            $created = app(VaulterDatabase::class)->write(fn () => Drive::query()->insertOrIgnore($owner + [
                'id' => UuidV7::generate(),
                'root_node_id' => UuidV7::generate(),
                'name' => 'Общий диск',
                'disk' => self::DISK,
                'created_by' => $user,
                'created_at' => now(),
                'updated_at' => now(),
            ]));
            $drive = Drive::query()->where($owner)->first() ?? abort(409);
        }
        abort_unless($drive->status === DriveStatus::Active && $drive->disk === self::DISK, 403);
        $tree = new self($drive, $user, array_column($projects, 'id'), app(NodeReadRepository::class));
        if ($created) {
            $tree->insert($drive->root_node_id, null, $drive->name, null);
        }

        return $tree;
    }

    public function ensureProjects(array $projects): void
    {
        if (! $projects) {
            return;
        }
        $existing = $this->visible()->whereKey(array_column($projects, 'drive_id'))->pluck('id')->flip();
        foreach ($projects as $project) {
            if ($existing->has($project->drive_id)) {
                continue;
            }
            $name = mb_strcut(preg_replace('~[^\p{L}\p{N} _()-]~u', ' ', $project->title), 0, 196);
            $this->insert($project->drive_id, $this->drive->root_node_id, trim($name).' · '.substr($project->id, -8), $project->id);
        }
    }

    /** @return Builder<Node> */
    public function visible(): Builder
    {
        return $this->scope($this->nodes->forStorage($this->drive));
    }

    /**
     * @param Builder<Node> $nodes
     * @return Builder<Node>
     */
    private function scope(Builder $nodes): Builder
    {
        return $nodes->where('tenant_id', $this->drive->tenant_id)
            ->where('properties->workspace', 'v1')
            ->where(fn (Builder $q) => $q->whereNull('properties->project')->orWhereIn('properties->project', $this->allowed));
    }

    public function find(string $id, NodeKind $kind): Node
    {
        return $this->visible()->where('kind', $kind)->find($id) ?? abort(404);
    }

    public function insert(string $id, ?string $parent, string $name, ?string $project, ?int $size = null): void
    {
        $created = app(VaulterDatabase::class)->write(fn () => Node::query()->insertOrIgnore([
            'id' => $id,
            'tenant_id' => $this->drive->tenant_id,
            'drive_id' => $this->drive->id,
            'profile' => $this->drive->profile,
            'parent_id' => $parent,
            'kind' => $size === null ? NodeKind::Folder->value : NodeKind::File->value,
            'name' => $name,
            'name_key' => NodeName::key($name),
            'size_bytes' => $size ?? 0,
            'created_by' => $this->user,
            'created_at' => now(),
            'updated_at' => now(),
            'properties' => json_encode(['workspace' => 'v1', 'project' => $project], JSON_THROW_ON_ERROR),
        ]));
        if (! $created) {
            abort_unless($size === null && $this->visible()->whereKey($id)->where('kind', NodeKind::Folder)
                ->where('parent_id', $parent)->where('name', $name)->exists(), 409);
        }
    }

    public function tag(string $id, Node $parent): void
    {
        $properties = ['workspace' => 'v1', 'project' => $parent->properties['project'] ?? null];
        $updated = app(VaulterDatabase::class)->write(fn () => $this->nodes->forStorage($this->drive)
            ->whereKey($id)->where('parent_id', $parent->id)->update(['properties' => $properties]));
        abort_unless($updated === 1, 409);
    }

    public function path(Node $folder): array
    {
        $crumbs = $this->nodes->breadcrumb($folder);
        abort_unless($crumbs->first()?->id === $this->drive->root_node_id && $crumbs->count() <= 34, 409);
        // Verify all ancestors in one scoped query before exposing any of their names.
        $visible = $this->visible()->where('kind', NodeKind::Folder)->whereKey($crumbs->modelKeys())->count();
        abort_unless($visible === $crumbs->count(), 404);

        return $crumbs->slice(1)->values()->map(fn (Node $node) => ['id' => $node->id, 'name' => $node->name])->all();
    }

    public function contents(Node $parent): array
    {
        $children = $this->scope($this->nodes->browsableChildren($this->drive, $parent))
            ->whereIn('kind', [NodeKind::Folder, NodeKind::Document, NodeKind::File])
            ->reorder()->orderByDesc('kind')->orderBy('name_key')->orderBy('id')->get();

        return [
            'id' => $parent->id,
            'path' => $this->path($parent),
            'items' => $children->map(fn (Node $node) => [
                'id' => $node->id,
                'name' => $node->name,
                'kind' => $node->kind->value,
                'sequence' => $node->sequence,
                'project' => $node->properties['project'] ?? null,
                'size' => (int) $node->size_bytes,
                'at' => $node->created_at,
            ]),
        ];
    }
}
