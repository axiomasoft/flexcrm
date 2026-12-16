<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Workspace;

use Illuminate\Database\PostgresConnection;
use Vaulter\Drive\Enums\NodeKind;
use Vaulter\Drive\Exceptions\Nodes\InvalidNodeNameException;
use Vaulter\Drive\Models\Drive;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Naming\PortableNamePolicy;

/** Route a previously authorized workspace request within the Files transaction. */
final readonly class CompanyDisk
{
    /** @param \Closure(Drive): DriveOffice $office */
    public function __construct(
        private PostgresConnection $db,
        private string $storage,
        private \Closure $office,
    ) {}

    public function handle(string $company, string $user, array $projects, string $action, array $input): array
    {
        if (isset($input['name'])) {
            try {
                $input['name'] = app(PortableNamePolicy::class)->apply($input['name']);
            } catch (InvalidNodeNameException) {
                abort(422);
            }
        }
        $files = new LocalFiles($this->db, $this->storage);
        $bytes = $action === 'upload' ? $files->decode($input['data']) : '';

        [$tree, $result] = $this->db->transaction(function () use ($company, $user, $projects, $action, $input, $bytes) {
            $tree = CompanyDrive::open($company, $user, $projects);
            $office = ($this->office)($tree->drive);
            if ($action === 'drive') {
                $tree->ensureProjects($projects);
            }
            $result = match ($action) {
                'download' => LocalFiles::locate($tree, $input['id']),
                'drive', 'folder', 'document', 'upload' => $this->inFolder(
                    $tree, $office, $tree->find($input['parent'] ?? $tree->drive->root_node_id, NodeKind::Folder),
                    $action, $input, $bytes,
                ),
                default => $this->onDocument($tree, $office, $tree->find($input['id'], NodeKind::Document), $action, $input),
            };

            return [$tree, $result];
        });

        // No filesystem or provider I/O while either cell transaction is open.
        return match ($action) {
            'download' => $files->download($result),
            'upload' => $files->publish($tree, $result, $bytes),
            'document-ai' => app(DocumentAssistant::class)->propose($result['id'], $input['prompt'], $input['selection'] ?? ''),
            default => $result,
        };
    }

    private function inFolder(CompanyDrive $tree, DriveOffice $office, Node $parent, string $action, array $input, string $bytes): array
    {
        if ($action === 'drive') {
            return $tree->contents($parent);
        }
        if ($action === 'upload') {
            return LocalFiles::reserve($tree, $parent, $input, $bytes);
        }
        $id = $office->create($action, $parent->id, $input['name'] ?? null);
        $tree->tag($id, $parent);

        return ['id' => $id];
    }

    private function onDocument(CompanyDrive $tree, DriveOffice $office, Node $node, string $action, array $input): array
    {
        if ($action === 'document-rename') {
            $office->rename($node->id, $input['name'], (int) $input['sequence']);

            return ['id' => $node->id];
        }

        return match ($action) {
            'document-info' => [
                'id' => $node->id,
                'name' => $node->name,
                'sequence' => $node->sequence,
                'parent' => $node->parent_id,
                'path' => $tree->path($tree->find($node->parent_id, NodeKind::Folder)),
            ],
            'document-ai' => ['id' => $node->id],
            'document-session' => $office->session($node->id),
            'document-comments', 'document-comment', 'document-reply', 'document-resolve' => $office->comments($node->id, $action, $input),
            'hub' => ['response' => $office->hub($input['operation'])],
            default => abort(404),
        };
    }
}
