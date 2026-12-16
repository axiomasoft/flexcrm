<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Workspace;

use FlexChassis\Kernel\Identifiers\UuidV7;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Vaulter\Drive\Exceptions\Nodes\InvalidNodeNameException;
use Vaulter\Drive\Naming\PortableNamePolicy;
use Vaulter\Drive\Support\NodeName;

/** Local encrypted storage for the SPA development stack. Project IDs come from the CRM admission. */
final class CompanyDisk
{
    private string $tenant;

    private string $drive;

    private string $root;

    private string $user;

    private array $allowed;

    /** @param \Closure(string): DriveOffice $office */
    public function __construct(private readonly PostgresConnection $db, private readonly string $storage, private readonly \Closure $office) {}

    public function handle(string $company, string $user, array $projects, string $action, array $input): array
    {
        $this->tenant = $company;
        $this->user = $user;
        $this->allowed = array_column($projects, 'id');
        if (isset($input['name'])) {
            try {
                $input['name'] = (new PortableNamePolicy)->apply($input['name']);
            } catch (InvalidNodeNameException) {
                abort(422);
            }
        }
        if ($action === 'upload') {
            $bytes = base64_decode($input['data'], true);
            abort_if($bytes === false || $bytes === '' || strlen($bytes) > 5 * 1024 * 1024, 422);
            $input['size'] = strlen($bytes);
            $input['hash'] = hash('sha256', $bytes);
        }
        $result = $this->db->transaction(function () use ($projects, $action, $input) {
            $this->openDrive($action === 'drive' ? $projects : []);
            if ($action === 'download') {
                return $this->file($input['id']);
            }
            if (in_array($action, ['document-session', 'document-rename', 'hub'], true)) {
                $node = $this->nodes()->where('id', $input['id'])->where('kind', 'document')->first() ?? abort(404);
                $office = ($this->office)($this->drive);
                if ($action === 'document-rename') {
                    $office->rename($node->id, $input['name'], (int) $input['sequence']);

                    return ['id' => $node->id];
                }
                if ($action === 'hub') {
                    return ['response' => $office->hub($input['operation'])];
                }

                return $office->session($node->id);
            }
            $parent = $this->folder($input['parent'] ?? $this->root);
            if ($action === 'drive') {
                return $this->contents($parent);
            }
            $project = $this->project($parent);
            if (in_array($action, ['document', 'folder'], true)) {
                $id = ($this->office)($this->drive)->create($action, $parent->id, $input['name'] ?? null);
                $this->db->table('files.v_nodes')->where('tenant_id', $this->tenant)->where('drive_id', $this->drive)
                    ->where('id', $id)->update(['properties' => json_encode(['workspace' => 'v1', 'project' => $project], JSON_THROW_ON_ERROR)]);

                return ['id' => $id];
            }

            return $this->reserveUpload($input, $parent->id, $project);
        });
        if ($action === 'download') {
            $bytes = Crypt::decryptString(file_get_contents($this->storage.'/'.$result['key']));
            abort_unless(hash_equals($result['hash'], hash('sha256', $bytes)), 409);

            return ['name' => $result['name'], 'data' => base64_encode($bytes)];
        }
        if ($action !== 'upload') {
            return $result;
        }
        if ($result['committed']) {
            return ['id' => $result['id']];
        }
        // Persist intent first. Only the matching operation can resume publishing this revision.
        $path = $this->storage.'/'.$result['key'];
        $temp = tempnam($this->storage, 'upload-');
        try {
            $encrypted = Crypt::encryptString($bytes);
            abort_unless(file_put_contents($temp, $encrypted) === strlen($encrypted) && rename($temp, $path), 503);
        } finally {
            if (is_file($temp)) {
                unlink($temp);
            }
        }
        $id = $result['id'];
        $this->db->transaction(function () use ($id, $input) {
            $this->nodes()->where('id', $id)->lockForUpdate()->first() ?? abort(404);
            $changed = $this->db->table('files.v_blobs')->where('tenant_id', $this->tenant)->where('id', $id)
                ->where('status', 'pending')->where('sha256', $input['hash'])
                ->update(['status' => 'committed', 'committed_at' => now(), 'ref_count' => 1]);
            if (! $changed) {
                return;
            }
            $this->db->table('files.v_file_revisions')->where('tenant_id', $this->tenant)->where('id', $id)
                ->update(['status' => 'committed', 'committed_at' => now()]);
            $this->db->table('files.v_files')->where('tenant_id', $this->tenant)->where('id', $id)
                ->update(['current_revision_id' => $id, 'revision_count' => 1]);
            $this->db->table('files.v_drives')->where('tenant_id', $this->tenant)->where('id', $this->drive)->increment('used_bytes', $input['size']);
        });

        return ['id' => $id];
    }

    private function openDrive(array $projects): void
    {
        $owner = ['tenant_id' => $this->tenant, 'profile' => 'company', 'owner_type' => 'company', 'owner_id' => $this->tenant];
        $db = $this->db;
        $drive = $db->table('files.v_drives')->where($owner)->first();
        if (! $drive) {
            $id = UuidV7::generate();
            $db->table('files.v_drives')->insertOrIgnore($owner + ['id' => $id, 'root_node_id' => UuidV7::generate(),
                'name' => 'Общий диск', 'disk' => 'workspace_local', 'created_by' => $this->user, 'created_at' => now(), 'updated_at' => now()]);
            $drive = $db->table('files.v_drives')->where($owner)->first() ?? abort(409);
            if ($drive->id === $id) {
                $this->drive = $id;
                $this->insertNode($drive->root_node_id, null, 'Общий диск', null);
            }
        }
        abort_unless($drive->status === 'active' && $drive->disk === 'workspace_local', 403);
        $this->drive = $drive->id;
        $this->root = $drive->root_node_id;
        if ($projects === []) {
            return;
        }
        $existing = $this->nodes()->whereIn('id', array_column($projects, 'drive_id'))->pluck('id')->all();
        foreach ($projects as $project) {
            if (! in_array($project->drive_id, $existing, true)) {
                $name = mb_strcut(preg_replace('~[^\p{L}\p{N} _()-]~u', ' ', $project->title), 0, 196);
                $this->insertNode($project->drive_id, $this->root, trim($name).' · '.substr($project->id, -8), $project->id);
            }
        }
    }

    private function nodes(): Builder
    {
        return $this->db->table('files.v_nodes')->where('tenant_id', $this->tenant)->where('drive_id', $this->drive)
            ->whereNull('trashed_at')->where('properties->workspace', 'v1')
            ->where(fn ($q) => $q->whereNull('properties->project')->orWhereIn('properties->project', $this->allowed));
    }

    private function project(object $node): ?string
    {
        return json_decode($node->properties, true, flags: JSON_THROW_ON_ERROR)['project'] ?? null;
    }

    private function folder(string $id): object
    {
        return $this->nodes()->where('kind', 'folder')->where('id', $id)->first() ?? abort(404);
    }

    private function insertNode(string $id, ?string $parent, string $name, ?string $project, ?int $size = null): void
    {
        $scope = ['tenant_id' => $this->tenant, 'drive_id' => $this->drive];
        $created = $this->db->table('files.v_nodes')->insertOrIgnore($scope + [
            'id' => $id, 'profile' => 'company', 'parent_id' => $parent, 'kind' => $size === null ? 'folder' : 'file',
            'name' => $name, 'name_key' => NodeName::key($name), 'size_bytes' => $size ?? 0, 'created_by' => $this->user,
            'created_at' => now(), 'updated_at' => now(), 'properties' => json_encode(['workspace' => 'v1', 'project' => $project], JSON_THROW_ON_ERROR),
        ]);
        if (! $created) {
            abort_unless($size === null && $this->nodes()->where('id', $id)->where('kind', 'folder')->where('parent_id', $parent)->where('name', $name)->exists(), 409);

            return;
        }
        // Vaulter maintains the ancestor closure through its Postgres trigger.
    }

    private function contents(object $parent): array
    {
        $path = [];
        for ($current = $parent; $current->parent_id; $current = $this->folder($current->parent_id)) {
            abort_if(count($path) > 32, 409);
            array_unshift($path, ['id' => $current->id, 'name' => $current->name]);
        }
        $children = $this->nodes()->where('parent_id', $parent->id)->where(function ($q) {
            $q->whereIn('kind', ['folder', 'document'])->orWhereIn('id', $this->db->table('files.v_files')
                ->where('tenant_id', $this->tenant)->whereNotNull('current_revision_id')->select('node_id'));
        })->orderByDesc('kind')->orderBy('name_key')->get();
        $items = $children->map(fn ($node) => ['id' => $node->id, 'name' => $node->name, 'kind' => $node->kind, 'sequence' => (int) $node->sequence,
            'project' => $this->project($node), 'size' => (int) $node->size_bytes, 'at' => $node->created_at]);

        return ['id' => $parent->id, 'path' => $path, 'items' => $items];
    }

    private function reserveUpload(array $input, string $parent, ?string $project): array
    {
        $id = $input['operation'];
        $scope = ['tenant_id' => $this->tenant, 'id' => $id];
        $key = $this->tenant.'-'.$id;
        $existing = $this->db->table('files.v_blobs')->where($scope)->first();
        if ($existing) {
            abort_unless($existing->storage_key === $key && $existing->sha256 === $input['hash']
                && in_array($existing->status, ['pending', 'committed'], true) && $this->nodes()->where('id', $id)
                    ->where('created_by', $this->user)->where('name', $input['name'])->where('parent_id', $parent)->exists(), 409);

            return ['id' => $id, 'key' => $key, 'committed' => $existing->status === 'committed'];
        }
        $this->insertNode($id, $parent, $input['name'], $project, $input['size']);
        $common = $scope + ['sha256' => $input['hash'], 'size_bytes' => $input['size']];
        $this->db->table('files.v_blobs')->insert($common + ['storage_key' => $key, 'disk' => 'workspace_local', 'scope_key' => $key]);
        $this->db->table('files.v_files')->insert($scope + ['node_id' => $id, 'size_bytes' => $input['size'], 'created_by' => $this->user, 'created_at' => now(), 'updated_at' => now()]);
        $this->db->table('files.v_file_revisions')->insert($common + ['file_id' => $id, 'number' => 1, 'blob_id' => $id,
            'original_name' => $input['name'], 'created_by' => $this->user, 'created_at' => now()]);

        return ['id' => $id, 'key' => $key, 'committed' => false];
    }

    private function file(string $id): array
    {
        $file = $this->nodes()->where('id', $id)->where('kind', 'file')->first() ?? abort(404);
        $scope = ['tenant_id' => $this->tenant, 'id' => $id];
        abort_unless($this->db->table('files.v_files')->where($scope)->where('current_revision_id', $id)->exists()
            && $this->db->table('files.v_file_revisions')->where($scope)->where('status', 'committed')
                ->whereNull('quarantined_at')->whereIn('scan_status', ['clean', 'not_required'])->exists(), 404);
        $blob = $this->db->table('files.v_blobs')->where($scope)->where('disk', 'workspace_local')
            ->whereNull('quarantined_at')->where('status', 'committed')->first() ?? abort(404);
        abort_unless($blob->storage_key === $this->tenant.'-'.$id, 409);

        return ['name' => $file->name, 'key' => $blob->storage_key, 'hash' => $blob->sha256];
    }
}
